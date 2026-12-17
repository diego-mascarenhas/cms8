<?php

namespace App\Services\Mail;

use App\Enums\EmailFolder;
use App\Models\Email;
use App\Models\Mailbox;
use App\Models\Team;
use App\Models\User;
use App\Services\Imap\MailboxConnectionService;
use App\Support\ApplicationDateTime;
use App\Support\MailComposeReplyForward;
use App\Support\SearchNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class MailInboxService
{
    public const PER_PAGE = 10;

    public function baseQuery(Team $team, ?User $viewer = null): Builder
    {
        $query = Email::query()
            ->where('team_id', $team->id)
            ->with(['mailbox:id,team_id,user_id,name,username'])
            ->orderByDesc('message_date')
            ->orderByDesc('id');

        if ($viewer !== null)
        {
            $mailboxIds = $team->mailboxes()
                ->visibleTo($viewer)
                ->pluck('id')
                ->all();

            if ($mailboxIds === [])
            {
                return $query->whereRaw('1 = 0');
            }

            $query->whereIn('mailbox_id', $mailboxIds);
        }

        return $query;
    }

    public function replyAddress(Email $email): ?string
    {
        $address = MailComposeReplyForward::extractEmailAddress((string) $email->from_address);

        return $email->folder === EmailFolder::Inbox && filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    public function emailForReply(User $user, int $id): Email
    {
        $email = $this->baseQuery($user->currentTeam, $user)->with('mailbox')->findOrFail($id);
        abort_unless($this->replyAddress($email), 422);

        return $email;
    }

    public function applyFolderFilter(Builder $query, string $folderKey): Builder
    {
        if ($folderKey === 'starred')
        {
            return $query
                ->where('flagged', true)
                ->whereNotIn('folder', [EmailFolder::Trash->value, EmailFolder::Spam->value]);
        }

        $folder = EmailFolder::tryFrom($folderKey) ?? EmailFolder::Inbox;

        return $query->where('folder', $folder->value);
    }

    public function applySearch(Builder $query, string $search): Builder
    {
        $term = trim($search);
        if ($term === '')
        {
            return $query;
        }

        SearchNormalizer::applyColumnsNavbarConditions($query, ['subject', 'from_address', 'to_address', 'body_text'], $term);

        return $query;
    }

    public function paginate(Team $team, string $folder, string $search, int $page = 1, ?User $viewer = null, string $mailboxScope = 'all'): LengthAwarePaginator
    {
        return $this->paginateGrouped($team, $folder, $search, $page, $viewer, $mailboxScope);
    }

    public function paginateGrouped(Team $team, string $folder, string $search, int $page = 1, ?User $viewer = null, string $mailboxScope = 'all'): LengthAwarePaginator
    {
        $groups = $this->senderGroups($team, $folder, $search, $viewer, $mailboxScope);
        $total = $groups->count();
        $items = $groups->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();

        return new Paginator(
            $items,
            $total,
            self::PER_PAGE,
            $page,
            ['path' => request()->url(), 'pageName' => 'page'],
        );
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function senderGroups(Team $team, string $folder, string $search, ?User $viewer = null, string $mailboxScope = 'all'): Collection
    {
        $query = $this->baseQuery($team, $viewer);
        $query = $this->applyFolderFilter($query, $folder);
        $query = $this->applySearch($query, $search);
        $query = $this->applyMailboxScope($query, $team, $viewer, $mailboxScope);

        return $query
            ->get()
            ->groupBy(fn (Email $email) => self::threadKey($email))
            ->map(fn (Collection $items, string $threadKey) => $this->buildSenderGroup($threadKey, $items))
            ->sortByDesc(fn (array $group) => $group['latest_timestamp'])
            ->values();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function threadForSender(Team $team, string $folder, string $search, string $senderKey, ?User $viewer = null, string $mailboxScope = 'all'): array
    {
        $group = $this->senderGroups($team, $folder, $search, $viewer, $mailboxScope)
            ->firstWhere('thread_key', $senderKey);

        return $group['emails'] ?? [];
    }

    public static function senderKeyFromAddress(string $fromAddress): string
    {
        $from = trim($fromAddress);

        if (preg_match('/<([^>]+)>/', $from, $matches))
        {
            return strtolower(trim($matches[1]));
        }

        return strtolower($from);
    }

    public static function threadKey(Email $email): string
    {
        $sender = self::senderKeyFromAddress((string) $email->from_address);
        $subject = self::normalizedSubject((string) $email->subject);
        if ($subject === '')
        {
            return $sender.'|id:'.$email->id;
        }

        return $sender.'|'.$subject;
    }

    public static function normalizedSubject(string $subject): string
    {
        $subject = trim($subject);
        $previous = null;
        while ($subject !== $previous)
        {
            $previous = $subject;
            $subject = trim((string) preg_replace(
                '/^(?:re|rv|aw|fw|fwd|res|respuesta|enc|ref|sv|vs)\s*:\s*/iu',
                '',
                $subject,
            ));
        }

        return mb_strtolower($subject);
    }

    /**
     * @param  Collection<int, Email>  $emails
     * @return array<string, mixed>
     */
    private function buildSenderGroup(string $senderKey, Collection $emails): array
    {
        $sorted = $emails
            ->sortByDesc(fn (Email $email) => [optional($email->message_date)?->timestamp ?? 0, $email->id])
            ->values();

        /** @var Email $latest */
        $latest = $sorted->first();
        $formattedEmails = $sorted
            ->map(fn (Email $email) => $this->formatForList($email))
            ->values()
            ->all();

        return [
            'sender_key' => self::senderKeyFromAddress((string) $latest->from_address),
            'thread_key' => $senderKey,
            'from' => $latest->from_address,
            'count' => $sorted->count(),
            'unread_count' => $sorted->filter(fn (Email $email) => ! $email->seen)->count(),
            'has_starred' => $sorted->contains(fn (Email $email) => $email->flagged),
            'seen' => $sorted->every(fn (Email $email) => $email->seen),
            'subject' => $latest->subject ?? '',
            'date' => $latest->message_date?->toIso8601String() ?? '',
            'date_list' => ApplicationDateTime::formatListDateTime($latest->message_date),
            'latest_timestamp' => optional($latest->message_date)?->timestamp ?? 0,
            'latest_email_id' => $latest->id,
            'email_ids' => $sorted->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'emails' => $formattedEmails,
            'flagged' => $latest->flagged,
            'id' => $latest->id,
            'mailbox_id' => $latest->mailbox_id,
            'mailbox_scope' => $this->mailboxScopeFor($latest),
            'mailbox_label' => $this->mailboxLabelFor($latest),
            'mailbox_name' => $latest->mailbox?->name,
        ];
    }

    public function paginateFlat(Team $team, string $folder, string $search, int $page = 1, ?User $viewer = null): LengthAwarePaginator
    {
        $query = $this->baseQuery($team, $viewer);
        $query = $this->applyFolderFilter($query, $folder);
        $query = $this->applySearch($query, $search);

        return $query->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /**
     * @return array<string, int>
     */
    public function folderCounts(Team $team, ?User $viewer = null): array
    {
        $scoped = fn (): Builder => $this->baseQuery($team, $viewer);

        $counts = (clone $scoped())
            ->reorder()
            ->selectRaw('folder, COUNT(*) as aggregate')
            ->groupBy('folder')
            ->pluck('aggregate', 'folder')
            ->all();

        $starred = (clone $scoped())
            ->reorder()
            ->where('flagged', true)
            ->whereNotIn('folder', [EmailFolder::Trash->value, EmailFolder::Spam->value])
            ->count();

        $unreadInbox = (clone $scoped())
            ->reorder()
            ->where('folder', EmailFolder::Inbox->value)
            ->where('seen', false)
            ->count();

        return [
            'inbox' => (int) ($counts[EmailFolder::Inbox->value] ?? 0),
            'sent' => (int) ($counts[EmailFolder::Sent->value] ?? 0),
            'draft' => (int) ($counts[EmailFolder::Draft->value] ?? 0),
            'spam' => (int) ($counts[EmailFolder::Spam->value] ?? 0),
            'trash' => (int) ($counts[EmailFolder::Trash->value] ?? 0),
            'archive' => (int) ($counts[EmailFolder::Archive->value] ?? 0),
            'starred' => $starred,
            'inbox_unread' => $unreadInbox,
        ];
    }

    /**
     * @param  list<int>  $emailIds
     */
    public function markRead(Team $team, array $emailIds, bool $read): int
    {
        $emails = $this->scopedIds($team, $emailIds)
            ->with('mailbox')
            ->get(['id', 'mailbox_id', 'message_id']);

        $updated = $this->scopedIds($team, $emailIds)->update(['seen' => $read]);
        $this->pushSeenFlagsToImap($emails, $read);

        return $updated;
    }

    public function markAllReadInFolder(Team $team, string $folder, bool $read = true): int
    {
        $query = Email::query()
            ->where('team_id', $team->id)
            ->where('seen', ! $read);

        $query = $this->applyFolderFilter($query, $folder);

        $emails = (clone $query)->with('mailbox')->get(['id', 'mailbox_id', 'message_id']);
        $updated = $query->update(['seen' => $read]);
        $this->pushSeenFlagsToImap($emails, $read);

        return $updated;
    }

    /**
     * @param  list<int>  $emailIds
     */
    public function moveToFolder(Team $team, array $emailIds, EmailFolder $folder): int
    {
        return $this->scopedIds($team, $emailIds)->update(['folder' => $folder->value]);
    }

    /**
     * @param  list<int>  $emailIds
     */
    public function toggleStar(Team $team, array $emailIds, ?bool $starred = null): int
    {
        $emails = $this->scopedIds($team, $emailIds)->get();
        $updated = 0;

        foreach ($emails as $email)
        {
            $newFlag = $starred ?? ! $email->flagged;
            if ($email->flagged !== $newFlag)
            {
                $email->update(['flagged' => $newFlag]);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * @param  list<int>  $emailIds
     */
    public function deletePermanently(Team $team, array $emailIds): int
    {
        return $this->scopedIds($team, $emailIds)->delete();
    }

    public function formatForList(Email $email): array
    {
        $messageDate = $email->message_date;
        if (! $email->relationLoaded('mailbox'))
        {
            $email->loadMissing('mailbox:id,team_id,user_id,name,username');
        }

        return [
            'id' => $email->id,
            'message_id' => $email->message_id,
            'subject' => $email->subject ?? '',
            'from' => $email->from_address,
            'to' => $email->to_address ?? '',
            'date' => $messageDate?->toIso8601String() ?? '',
            'date_display' => ApplicationDateTime::formatDateTime($messageDate),
            'date_list' => ApplicationDateTime::formatListDateTime($messageDate),
            'date_short' => ApplicationDateTime::formatShortDateTime($messageDate),
            'body' => $email->body_html ?: $email->body_text ?: '',
            'body_text' => (string) ($email->body_text ?? ''),
            'attachments' => [],
            'seen' => $email->seen,
            'flagged' => $email->flagged,
            'folder' => $email->folder instanceof EmailFolder ? $email->folder->value : (string) $email->folder,
            'mailbox_id' => $email->mailbox_id,
            'mailbox_scope' => $this->mailboxScopeFor($email),
            'mailbox_label' => $this->mailboxLabelFor($email),
            'mailbox_name' => $email->mailbox?->name,
        ];
    }

    private function applyMailboxScope(Builder $query, Team $team, ?User $viewer, string $mailboxScope): Builder
    {
        $scope = in_array($mailboxScope, ['all', 'team', 'personal'], true) ? $mailboxScope : 'all';
        if ($scope === 'all' || $viewer === null)
        {
            return $query;
        }

        if ($scope === 'team')
        {
            $ids = $team->teamMailboxes()->pluck('id')->all();

            return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn('mailbox_id', $ids);
        }

        $ids = $team->mailboxes()->forUser($viewer)->pluck('id')->all();

        return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn('mailbox_id', $ids);
    }

    private function mailboxScopeFor(Email $email): string
    {
        return $email->mailbox?->isPersonal() ? 'personal' : 'team';
    }

    private function mailboxLabelFor(Email $email): string
    {
        return $email->mailbox?->isPersonal()
            ? (string) __('Personal')
            : (string) __('Team');
    }

    /**
     * @param  list<int>  $emailIds
     */
    private function scopedIds(Team $team, array $emailIds): Builder
    {
        return Email::query()
            ->where('team_id', $team->id)
            ->whereIn('id', $emailIds);
    }

    /**
     * @param  Collection<int, Email>  $emails
     */
    private function pushSeenFlagsToImap(Collection $emails, bool $seen): void
    {
        if ($emails->isEmpty())
        {
            return;
        }

        $imap = app(MailboxConnectionService::class);

        $emails
            ->groupBy('mailbox_id')
            ->each(function (Collection $group, mixed $mailboxId) use ($imap, $seen): void
            {
                $mailbox = $group->first()?->mailbox;
                if (! $mailbox instanceof Mailbox)
                {
                    $mailbox = Mailbox::query()->find($mailboxId);
                }

                if (! $mailbox instanceof Mailbox)
                {
                    return;
                }

                try
                {
                    $imap->applySeenFlags(
                        $mailbox,
                        $group->pluck('message_id')->filter()->values()->all(),
                        $seen,
                    );
                } catch (\Throwable $e)
                {
                    Log::warning('Mail mark-read IMAP push failed', [
                        'mailbox_id' => $mailbox->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }

    public function detectFolderForIncoming(string $fromAddress, string $mailboxUsername): EmailFolder
    {
        $from = strtolower(trim($fromAddress));
        $mailbox = strtolower(trim($mailboxUsername));

        if ($mailbox !== '' && (str_contains($from, $mailbox) || str_contains($from, '<'.$mailbox.'>')))
        {
            return EmailFolder::Sent;
        }

        return EmailFolder::Inbox;
    }

    public function paginationLabel(LengthAwarePaginator $paginator): string
    {
        if ($paginator->total() === 0)
        {
            return '0-0 of 0';
        }

        return $paginator->firstItem().'-'.$paginator->lastItem().' of '.$paginator->total();
    }
}
