<?php

namespace App\Http\Controllers\Api;

use App\Enums\CommunicationChannel;
use App\Enums\CommunicationStatus;
use App\Http\Controllers\Api\Concerns\ChecksTeamModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreCommunicationRequest;
use App\Models\Communication;
use App\Models\Team;
use App\Services\Communications\CommunicationService;
use App\Services\MailBabyService;
use App\Support\SearchNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CommunicationController extends Controller
{
    use ChecksTeamModule;

    /** @var list<string> */
    private const SORTS = [
        'id',
        'created_at',
        'sent_at',
        'status',
        'channel',
        'subject',
        'recipient_email',
        'recipient_name',
        'recipient_phone',
    ];

    public function __construct(private CommunicationService $communications) {}

    public function index(Request $request): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'channel' => 'nullable|string',
            'status' => 'nullable|string',
            'sent_today' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
            'sort' => ['nullable', 'string', Rule::in(self::SORTS)],
            'order' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);

        $sort = $validated['sort'] ?? 'id';
        $order = $validated['order'] ?? 'desc';

        $query = Communication::query()
            ->where('team_id', $team->id)
            ->with('contact')
            ->orderBy($sort, $order);

        if ($sort !== 'id')
        {
            $query->orderBy('id', $order);
        }

        $channel = CommunicationChannel::tryFrom((string) ($validated['channel'] ?? ''));
        if ($channel)
        {
            $query->where('channel', $channel);
        }

        $status = CommunicationStatus::tryFrom((string) ($validated['status'] ?? ''));
        if ($request->boolean('sent_today'))
        {
            $query->where('status', CommunicationStatus::Sent)
                ->whereDate('sent_at', now()->toDateString());
        } elseif ($status)
        {
            $query->where('status', $status);
        }

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '')
        {
            SearchNormalizer::applyColumnsNavbarConditions(
                $query,
                ['subject', 'recipient_email', 'recipient_name', 'from_name', 'from_address'],
                $search,
                'recipient_phone',
            );
        }

        $perPage = (int) ($validated['per_page'] ?? 20);
        $paginator = $query->paginate($perPage);
        $paginator->setPath($request->url());
        $paginator->appends($request->query());

        $items = $paginator->getCollection()
            ->map(fn (Communication $communication) => $this->communications->format($communication, false))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        return response()->json([
            'success' => true,
            'data' => $this->communications->stats($team),
        ]);
    }

    public function channels(Request $request): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        return response()->json([
            'success' => true,
            'data' => $this->communications->channelStatus($team),
        ]);
    }

    public function store(StoreCommunicationRequest $request): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $attachments = $request->file('attachments', []);
        if ($attachments instanceof UploadedFile)
        {
            $attachments = [$attachments];
        }

        $attachments = array_values(array_filter(
            is_array($attachments) ? $attachments : [],
            fn ($file) => $file instanceof UploadedFile,
        ));

        $communication = $this->communications->create(
            $team,
            $request->validated(),
            $request->user(),
            $attachments,
        );

        return response()->json([
            'success' => true,
            'message' => __('Communication queued successfully'),
            'data' => $this->communications->format($communication),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $communication = $this->findForTeam($team, $id);
        if (! $communication)
        {
            return response()->json([
                'success' => false,
                'message' => __('Communication not found'),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->communications->format($communication),
        ]);
    }

    public function downloadAttachment(Request $request, int $id, int $media): BinaryFileResponse|JsonResponse
    {
        if ($request->attributes->get('media_fetch') === true)
        {
            $communication = Communication::withoutGlobalScopes()->whereKey($id)->first();
        } else
        {
            $team = $this->resolveTeam($request);
            if ($team instanceof JsonResponse)
            {
                return $team;
            }

            $communication = $this->findForTeam($team, $id);
        }

        if (! $communication)
        {
            return response()->json([
                'success' => false,
                'message' => __('Communication not found'),
            ], 404);
        }

        $file = $communication->getMedia('attachments')->firstWhere('id', $media);
        $path = $file?->getPath();
        if (! $file || ! is_string($path) || ! is_file($path))
        {
            return response()->json([
                'success' => false,
                'message' => __('File not found'),
            ], 404);
        }

        return response()->download($path, $file->file_name, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
        ]);
    }

    public function log(Request $request, int $id): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $communication = $this->findForTeam($team, $id);
        if (! $communication)
        {
            return response()->json([
                'success' => false,
                'message' => __('Communication not found'),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->deliveryLogPayload($communication),
        ]);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $team = $this->resolveTeam($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        $communication = $this->findForTeam($team, $id);
        if (! $communication)
        {
            return response()->json([
                'success' => false,
                'message' => __('Communication not found'),
            ], 404);
        }

        if (! $communication->canResend())
        {
            return response()->json([
                'success' => false,
                'message' => __('Only sent or failed communications can be resent.'),
            ], 422);
        }

        $communication = $this->communications->retry($communication);

        return response()->json([
            'success' => true,
            'message' => __('Communication queued successfully'),
            'data' => $this->communications->format($communication),
        ]);
    }

    public function docsToken(Request $request): JsonResponse
    {
        $team = $this->teamOrError($request);
        if ($team instanceof JsonResponse)
        {
            return $team;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'api_token' => $this->plainTeamApiToken($team),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveryLogPayload(Communication $communication): array
    {
        $metadata = is_array($communication->metadata) ? $communication->metadata : [];
        $mailId = is_string($metadata['provider_message_id'] ?? null) ? trim($metadata['provider_message_id']) : '';
        $provider = is_string($metadata['email_provider'] ?? null) ? $metadata['email_provider'] : null;
        $record = null;

        if ($communication->channel === CommunicationChannel::Email && $mailId !== '' && config('services.mailbaby.api_key'))
        {
            $record = app(MailBabyService::class)->findDeliveryRecord($mailId, null, null, null);
        }

        return [
            'found' => (bool) ($record['found'] ?? false),
            'id' => $record['id'] ?? ($mailId !== '' ? $mailId : null),
            'delivered' => $record['delivered'] ?? null,
            'code' => $record['code'] ?? null,
            'response' => $record['response'] ?? null,
            'created' => $record['created'] ?? null,
            'user' => $record['user'] ?? null,
            'subject' => $record['subject'] ?? null,
            'from' => $record['from'] ?? null,
            'to' => $record['to'] ?? null,
            'email_provider' => $provider,
            'error_message' => $communication->error_message,
        ];
    }

    private function findForTeam(Team $team, int $id): ?Communication
    {
        return Communication::query()
            ->where('team_id', $team->id)
            ->whereKey($id)
            ->first();
    }

    private function resolveTeam(Request $request): Team|JsonResponse
    {
        $fromToken = $request->attributes->get('team');
        if ($fromToken instanceof Team)
        {
            $this->ensureTeamModule($fromToken, 'communications');

            return $fromToken;
        }

        return $this->teamOrError($request);
    }

    private function plainTeamApiToken(Team $team): ?string
    {
        $tokens = $team->getApiTokens();
        $plainToken = $tokens[0]['plain'] ?? $team->getSetting('api_token_plain', null);
        if (is_string($plainToken) && $plainToken !== '')
        {
            return $plainToken;
        }

        if ($tokens !== [] || $team->getSetting('api_token_hash'))
        {
            $created = $team->createApiToken('API Access Token', '*');

            return $created['plain'];
        }

        return null;
    }
}
