<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ChecksTeamModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GameEmailReplyRequest;
use App\Mail\ComposeMessage;
use App\Models\Email;
use App\Services\GameExperienceService;
use App\Services\Mail\MailInboxService;
use App\Support\MailComposeReplyForward;
use App\Traits\ConfiguresTeamMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class MailInboxController extends Controller
{
    use ChecksTeamModule;
    use ConfiguresTeamMail;

    public function __construct(
        private MailInboxService $mailInbox,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        if ($denied = $this->ensureTeamModule($team, 'mailer'))
        {
            return $denied;
        }

        $validated = $request->validate([
            'folder' => 'nullable|string|max:32',
            'search' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $folder = $validated['folder'] ?? 'inbox';
        $search = $validated['search'] ?? '';
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? MailInboxService::PER_PAGE);

        $viewer = $request->routeIs('api.growhit-game.emails') ? $request->user() : null;
        $paginator = $this->mailInbox->paginateFlat($team, $folder, $search, $page, $viewer);
        $paginator->setPath($request->url());
        $paginator->appends($request->query());

        $items = $paginator->getCollection()
            ->map(fn (Email $email): array => $this->mailInbox->formatForList($email)
                + ($viewer ? ['reply_address' => $this->mailInbox->replyAddress($email)] : []))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'folder_counts' => $this->mailInbox->folderCounts($team, $viewer),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'label' => $this->mailInbox->paginationLabel($paginator),
            ],
        ]);
    }

    public function reply(GameEmailReplyRequest $request, int $id, GameExperienceService $experience): JsonResponse
    {
        $user = $request->user();
        $email = $this->mailInbox->emailForReply($user, $id);
        $reply = MailComposeReplyForward::replyPayload([
            'from' => $email->from_address,
            'subject' => Str::squish((string) $email->subject),
        ], 'inbox');
        $this->configureMailForTeam($user->currentTeam);
        $message = trim($request->validated('message'));
        $signature = trim((string) $email->mailbox?->signature);
        if ($signature !== '' && ! str_contains($message, $signature))
        {
            $message .= "\n\n".$signature;
        }
        $sent = Mail::to($reply['recipients'])->send(new ComposeMessage(
            Str::limit($reply['subject'], 255, ''),
            $message,
            $email->message_id,
        ));
        abort_unless($sent, 502);
        $experience->award($email->team_id, $user->id, 'email_reply', 'email:'.$email->id, $email->message_date);

        return response()->json(['success' => true]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        if ($denied = $this->ensureTeamModule($team, 'mailer'))
        {
            return $denied;
        }

        $email = Email::query()
            ->where('team_id', $team->id)
            ->whereKey($id)
            ->first();

        if (! $email)
        {
            return response()->json([
                'success' => false,
                'message' => __('Correo no encontrado.'),
            ], 404);
        }

        if (! $email->seen)
        {
            $email->update(['seen' => true]);
        }

        return response()->json([
            'success' => true,
            'data' => $this->mailInbox->formatForList($email->fresh()),
        ]);
    }
}
