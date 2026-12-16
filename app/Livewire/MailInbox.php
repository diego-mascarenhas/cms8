<?php

namespace App\Livewire;

use App\Enums\EmailFolder;
use App\Enums\MailboxInboundKind;
use App\Models\Email;
use App\Models\Enterprise;
use App\Models\Team;
use App\Services\GameExperienceService;
use App\Services\Imap\MailboxConnectionService;
use App\Services\Mail\MailboxInboundActionService;
use App\Services\Mail\MailboxInboundClassifier;
use App\Services\Mail\MailboxInvoiceExpenseDraft;
use App\Services\Mail\MailInboxService;
use App\Support\MailComposeReplyForward;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;

class MailInbox extends Component
{
    use WithPagination;

    public string $folder = 'inbox';

    /** all | team | personal */
    public string $mailboxScope = 'all';

    public string $search = '';

    /** @var list<int> */
    public array $selectedIds = [];

    public ?int $selectedEmailId = null;

    public ?string $expandedSenderKey = null;

    public bool $selectAllOnPage = false;

    public ?string $statusMessage = null;

    public ?string $statusType = null;

    protected $paginationTheme = 'bootstrap';

    protected MailInboxService $inboxService;

    public function boot(MailInboxService $inboxService): void
    {
        $this->inboxService = $inboxService;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    #[On('mail-set-folder')]
    public function setFolder(string $folder): void
    {
        $this->folder = $folder;
        $this->resetPage();
        $this->selectedEmailId = null;
        $this->expandedSenderKey = null;
        $this->clearSelection();
    }

    public function setMailboxScope(string $scope): void
    {
        $this->mailboxScope = in_array($scope, ['all', 'team', 'personal'], true) ? $scope : 'all';
        $this->resetPage();
        $this->selectedEmailId = null;
        $this->expandedSenderKey = null;
        $this->clearSelection();
    }

    public function refreshMailbox(MailboxConnectionService $mailboxService): void
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            $this->flashStatus(__('No hay equipo seleccionado.'), 'danger');

            return;
        }

        $mailboxes = $team->mailboxes()->visibleTo(auth()->user())->get();
        if ($mailboxes->isEmpty())
        {
            $this->flashStatus(__('No hay casillas configuradas. Añade una en Gestionar casillas.'), 'danger');

            return;
        }

        $synced = 0;
        foreach ($mailboxes as $mailbox)
        {
            try
            {
                $synced += $mailboxService->syncMessages($mailbox, 250);
            } catch (ConnectionFailedException $e)
            {
                Log::warning('Mail refresh sync failed', ['mailbox_id' => $mailbox->id, 'error' => $e->getMessage()]);
            } catch (\Throwable $e)
            {
                Log::warning('Mail refresh sync failed', ['mailbox_id' => $mailbox->id, 'error' => $e->getMessage()]);
            }
        }

        $this->resetPage();
        $this->flashStatus(
            __('Sincronización completada. :count mensajes procesados.', ['count' => $synced]),
            'success',
        );
        $this->broadcastInboxCountChanged();
    }

    public function selectEmail(int $emailId): void
    {
        $email = $this->findTeamEmail($emailId);
        if (! $email)
        {
            return;
        }

        $this->selectedEmailId = $emailId;
        $this->expandedSenderKey = MailInboxService::threadKey($email);
        if (! $email->seen)
        {
            $team = $this->currentTeam();
            if ($team)
            {
                $this->inboxService->markRead($team, [$emailId], true);
            }
            $this->broadcastInboxCountChanged();
        }
    }

    public function toggleSenderExpand(string $senderKey): void
    {
        $this->expandedSenderKey = $this->expandedSenderKey === $senderKey ? null : $senderKey;
    }

    public function closeEmailView(): void
    {
        $this->selectedEmailId = null;
        $this->expandedSenderKey = null;
    }

    public function updatedSelectAllOnPage(bool $value): void
    {
        $pageIds = collect($this->paginatedSenderGroups()->items())
            ->flatMap(fn (array $group) => $group['email_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($value)
        {
            $this->selectedIds = array_values(array_unique(array_merge($this->selectedIds, $pageIds)));
        } else
        {
            $this->selectedIds = array_values(array_diff($this->selectedIds, $pageIds));
        }
    }

    public function markSelectedRead(): void
    {
        if ($this->shouldMarkEntireFolderReadState())
        {
            $this->markAllInCurrentFolderRead();

            return;
        }

        $this->bulkMarkRead(true);
    }

    public function markSelectedUnread(): void
    {
        if ($this->selectedIds === [])
        {
            $this->markAllInCurrentFolderUnread();

            return;
        }

        $this->bulkMarkRead(false);
    }

    public function deleteSelected(): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        if ($this->folder === EmailFolder::Trash->value)
        {
            $this->inboxService->deletePermanently($team, $this->selectedIds);
            $this->flashStatus(__('Mensajes eliminados permanentemente.'), 'success');
        } else
        {
            $this->inboxService->moveToFolder($team, $this->selectedIds, EmailFolder::Trash);
            $this->flashStatus(__('Mensajes movidos a la papelera.'), 'success');
        }

        $this->afterBulkAction();
    }

    public function archiveSelected(): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        $this->classifySelected($team, EmailFolder::Archive);
        $this->flashStatus(__('Mensajes archivados.'), 'success');
        $this->afterBulkAction();
    }

    public function moveSelectedToSpam(): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        $this->classifySelected($team, EmailFolder::Spam);
        $this->flashStatus(__('Mensajes movidos a spam.'), 'success');
        $this->afterBulkAction();
    }

    private function classifySelected(Team $team, EmailFolder $folder): void
    {
        $classified = $team->getConnection()->transaction(function () use ($team, $folder): array
        {
            $ids = $this->inboxService->baseQuery($team, auth()->user())
                ->whereKey($this->selectedIds)
                ->where('folder', EmailFolder::Inbox->value)
                ->lockForUpdate()->pluck('id')->all();

            return $this->inboxService->moveToFolder($team, $this->selectedIds, $folder) ? $ids : [];
        });

        foreach ($classified as $id)
        {
            app(GameExperienceService::class)->award($team->id, auth()->id(), 'email_archive', 'email:'.$id);
        }
    }

    public function moveSelectedFromSpam(): void
    {
        $this->moveSelectedToInbox();
    }

    public function moveSelectedToInbox(): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        $this->inboxService->moveToFolder($team, $this->selectedIds, EmailFolder::Inbox);
        $this->flashStatus(__('Mensajes movidos a la bandeja de entrada.'), 'success');
        $this->afterBulkAction();
    }

    public function moveSelectedToDraft(): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        $this->inboxService->moveToFolder($team, $this->selectedIds, EmailFolder::Draft);
        $this->flashStatus(__('Mensajes movidos a borradores.'), 'success');
        $this->afterBulkAction();
    }

    public function toggleStarFor(int $emailId): void
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return;
        }

        $this->inboxService->toggleStar($team, [$emailId]);
    }

    public function toggleStarSelected(): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        $this->inboxService->toggleStar($team, $this->selectedIds);
        $this->clearSelection();
    }

    /**
     * @param  list<int>  $emailIds
     */
    public function toggleGroupSelection(array $emailIds): void
    {
        $emailIds = array_values(array_map('intval', $emailIds));
        if ($emailIds === [])
        {
            return;
        }

        $allSelected = count(array_intersect($emailIds, $this->selectedIds)) === count($emailIds);

        if ($allSelected)
        {
            $this->selectedIds = array_values(array_diff($this->selectedIds, $emailIds));
        } else
        {
            $this->selectedIds = array_values(array_unique(array_merge($this->selectedIds, $emailIds)));
        }
    }

    public function forwardSelected(): void
    {
        $email = $this->selectedEmail;
        if ($email === null)
        {
            return;
        }

        $payload = MailComposeReplyForward::forwardPayload($email);
        $this->dispatch('open-mail-compose', ...$payload);
    }

    public function replyToSelected(): void
    {
        $email = $this->selectedEmail;
        if ($email === null)
        {
            return;
        }

        $payload = MailComposeReplyForward::replyPayload($email, $this->folder);
        $payload['replyToId'] = $email['id'];
        $this->dispatch('open-mail-compose', ...$payload);
    }

    public function assistEmail(int $emailId): void
    {
        $email = $this->findTeamEmail($emailId);
        if ($email === null)
        {
            $this->flashStatus(__('No se encontró el mensaje.'), 'danger');

            return;
        }

        $summary = app(MailboxInboundActionService::class)->handle($email);
        $email->refresh();
        if ($summary !== '' && $email->inbound_handled_at !== null)
        {
            app(GameExperienceService::class)->award($email->team_id, auth()->id(), 'email_archive', 'email:'.$email->id);
        }
        $body = trim((string) ($email->body_text ?: strip_tags((string) $email->body_html)));
        $kind = app(MailboxInboundClassifier::class)->classify(
            (string) $email->from_address,
            (string) $email->subject,
            $body,
        )['kind'];

        $this->selectedEmailId = $email->id;
        $this->expandedSenderKey = MailInboxService::threadKey($email);

        if (in_array($kind, [MailboxInboundKind::HardBounce, MailboxInboundKind::SoftBounce, MailboxInboundKind::PolicyBounce], true))
        {
            $this->flashStatus(
                $summary !== '' ? $summary : __('Este aviso ya estaba clasificado.'),
                'success',
            );

            return;
        }

        $formatted = $this->inboxService->formatForList($email);
        $plain = trim(html_entity_decode(strip_tags((string) ($formatted['body'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $draft = app(MailboxInvoiceExpenseDraft::class);
        if ($draft->isInvoice((string) ($formatted['subject'] ?? ''), $plain))
        {
            $team = $this->currentTeam();
            $enterpriseId = $team === null ? null : $this->enterpriseIdForSender($team, (string) ($formatted['from'] ?? ''));
            $this->redirect(route('expense.create', $draft->toExpenseQuery(
                (string) ($formatted['from'] ?? ''),
                (string) ($formatted['subject'] ?? ''),
                $plain,
                $enterpriseId,
            )));

            return;
        }

        $payload = MailComposeReplyForward::replyPayload($formatted, $this->folder);
        $payload['replyToId'] = $email->id;
        $payload['suggest'] = true;
        if ($summary !== '')
        {
            $this->flashStatus($summary, 'success');
        }

        $this->dispatch('open-mail-compose', ...$payload);
    }

    public function markGroupRead(array $emailIds): void
    {
        $this->markEmailsReadState($emailIds, true);
    }

    public function markGroupUnread(array $emailIds): void
    {
        $this->markEmailsReadState($emailIds, false);
    }

    public function markSingleRead(int $emailId): void
    {
        $this->markEmailsReadState([$emailId], true);
    }

    public function markSingleUnread(int $emailId): void
    {
        $this->markEmailsReadState([$emailId], false);
    }

    /**
     * @param  list<int>  $emailIds
     */
    private function markEmailsReadState(array $emailIds, bool $read): void
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return;
        }

        $emailIds = array_values(array_unique(array_map('intval', $emailIds)));
        if ($emailIds === [])
        {
            return;
        }

        $this->inboxService->markRead($team, $emailIds, $read);
        $this->flashStatus(
            $read ? __('Marcados como leídos.') : __('Marcados como no leídos.'),
            'success',
        );
        $this->broadcastInboxCountChanged();
    }

    public function deleteSingle(int $emailId): void
    {
        $this->selectedIds = [$emailId];
        $this->deleteSelected();
    }

    public function archiveSingle(int $emailId): void
    {
        $this->selectedIds = [$emailId];
        $this->archiveSelected();
    }

    public function moveSingleToSpam(int $emailId): void
    {
        $this->selectedIds = [$emailId];
        $this->moveSelectedToSpam();
    }

    public function moveSingleFromSpam(int $emailId): void
    {
        $this->selectedIds = [$emailId];
        $this->moveSelectedFromSpam();
    }

    public function moveSingleToInbox(int $emailId): void
    {
        $this->selectedIds = [$emailId];
        $this->moveSelectedToInbox();
    }

    public function goToPreviousPage(): void
    {
        if ($this->paginatedSenderGroups()->onFirstPage())
        {
            return;
        }

        $this->previousPage();
        $this->clearSelection();
    }

    public function goToNextPage(): void
    {
        if (! $this->paginatedSenderGroups()->hasMorePages())
        {
            return;
        }

        $this->nextPage();
        $this->clearSelection();
    }

    public function getFolderCountsProperty(): array
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return [];
        }

        return $this->inboxService->folderCounts($team, auth()->user());
    }

    public function getPaginationLabelProperty(): string
    {
        return $this->inboxService->paginationLabel($this->paginatedSenderGroups());
    }

    public function getSelectedEmailProperty(): ?array
    {
        if ($this->selectedEmailId === null)
        {
            return null;
        }

        $email = $this->findTeamEmail($this->selectedEmailId);

        return $email ? $this->inboxService->formatForList($email) : null;
    }

    public function getSenderThreadProperty(): array
    {
        if ($this->expandedSenderKey === null)
        {
            return [];
        }

        $team = $this->currentTeam();
        if (! $team)
        {
            return [];
        }

        return $this->inboxService->threadForSender(
            $team,
            $this->folder,
            $this->search,
            $this->expandedSenderKey,
            auth()->user(),
            $this->mailboxScope,
        );
    }

    public function render()
    {
        return view('livewire.mail-inbox', [
            'senderGroupsPage' => $this->paginatedSenderGroups(),
            'folderCounts' => $this->folderCounts,
            'paginationLabel' => $this->paginationLabel,
        ]);
    }

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginatedSenderGroups(): LengthAwarePaginator
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, MailInboxService::PER_PAGE);
        }

        return $this->inboxService->paginateGrouped(
            $team,
            $this->folder,
            $this->search,
            $this->getPage(),
            auth()->user(),
            $this->mailboxScope,
        );
    }

    private function bulkMarkRead(bool $read): void
    {
        $team = $this->currentTeam();
        if (! $team || $this->selectedIds === [])
        {
            return;
        }

        $this->inboxService->markRead($team, $this->selectedIds, $read);
        $this->flashStatus(
            $read ? __('Marcados como leídos.') : __('Marcados como no leídos.'),
            'success',
        );
        $this->clearSelection();
        $this->broadcastInboxCountChanged();
    }

    private function markAllInCurrentFolderRead(): void
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return;
        }

        $updated = $this->inboxService->markAllReadInFolder($team, $this->folder, true);
        if ($updated === 0)
        {
            $this->flashStatus(__('No hay correos sin leer en esta carpeta.'), 'success');

            return;
        }

        $this->flashStatus(__('Marcados como leídos.'), 'success');
        $this->clearSelection();
        $this->broadcastInboxCountChanged();
    }

    private function markAllInCurrentFolderUnread(): void
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return;
        }

        $updated = $this->inboxService->markAllReadInFolder($team, $this->folder, false);
        if ($updated === 0)
        {
            $this->flashStatus(__('No hay correos leídos en esta carpeta.'), 'success');

            return;
        }

        $this->flashStatus(__('Marcados como no leídos.'), 'success');
        $this->clearSelection();
        $this->broadcastInboxCountChanged();
    }

    private function afterBulkAction(): void
    {
        if ($this->selectedEmailId !== null && in_array($this->selectedEmailId, $this->selectedIds, true))
        {
            $this->selectedEmailId = null;
        }

        $this->clearSelection();
        $this->broadcastInboxCountChanged();
    }

    private function clearSelection(): void
    {
        $this->selectedIds = [];
        $this->selectAllOnPage = false;
    }

    private function shouldMarkEntireFolderReadState(): bool
    {
        if ($this->selectedIds === [] || $this->selectAllOnPage)
        {
            return true;
        }

        $team = $this->currentTeam();
        if (! $team)
        {
            return false;
        }

        $unreadIds = Email::query()
            ->where('team_id', $team->id)
            ->where('seen', false)
            ->where('folder', EmailFolder::tryFrom($this->folder)?->value ?? EmailFolder::Inbox->value)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($unreadIds === [])
        {
            return false;
        }

        return count(array_intersect($unreadIds, $this->selectedIds)) === 0;
    }

    private function findTeamEmail(int $emailId): ?Email
    {
        $team = $this->currentTeam();
        if (! $team)
        {
            return null;
        }

        return Email::query()
            ->where('team_id', $team->id)
            ->whereKey($emailId)
            ->whereIn(
                'mailbox_id',
                $team->mailboxes()->visibleTo(auth()->user())->pluck('id'),
            )
            ->with(['mailbox:id,team_id,user_id,name,username'])
            ->first();
    }

    private function currentTeam(): ?Team
    {
        return auth()->user()?->currentTeam;
    }

    private function flashStatus(string $message, string $type): void
    {
        $this->statusMessage = $message;
        $this->statusType = $type;
    }

    private function enterpriseIdForSender(Team $team, string $from): ?int
    {
        $address = MailComposeReplyForward::extractEmailAddress($from);
        if ($address === '' || ! str_contains($address, '@'))
        {
            return null;
        }

        $id = Enterprise::query()
            ->where('team_id', $team->id)
            ->whereHas('contacts', function ($query) use ($address): void
            {
                $query->withoutGlobalScopes()->whereRaw('LOWER(contacts.email) = ?', [$address]);
            })
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function broadcastInboxCountChanged(): void
    {
        $this->dispatch('mail-inbox-updated');
        $this->dispatch('mail-inbox-updated')->to(MailNavbarIcon::class);
    }
}
