<?php

namespace App\Services;

use App\Contracts\WhatsAppGateway;
use App\Helpers\AssistantCategoryAssignmentNote;
use App\Helpers\AssistantSparePartNote;
use App\Helpers\ShopCustomerPrices;
use App\Helpers\WhatsAppCartPresenter;
use App\Helpers\WhatsAppCartProductFinder;
use App\Helpers\WhatsAppCartSessionKey;
use App\Helpers\WhatsAppLastOfferedProduct;
use App\Helpers\WhatsAppNaturalCartPhrase;
use App\Helpers\WhatsAppOutboundText;
use App\Mail\IncomingMessageNotification;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DocumentIngestion;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\ShoppingCart;
use App\Models\Store;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\BilledUsage;
use App\Services\Billing\McpClientDiscount;
use App\Services\Billing\SubscriptionCatalogText;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppAutoReplyGuard;
use App\Services\WhatsApp\WhatsAppContactSheetImportService;
use App\Services\WhatsApp\WhatsAppCustomerServiceWindow;
use App\Services\WhatsApp\WhatsAppInvoiceSheetImportService;
use App\Services\WhatsApp\WhatsAppTaskSheetImportService;
use App\Support\NewUserWelcomeEmailNotifier;
use Carbon\Carbon;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QROptions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Twilio\Rest\Client;

class WhatsAppMessageOrchestrator implements WhatsAppGateway
{
    protected $client;

    protected $team;

    protected $config;

    /** @var WhatsAppGateway|null Override for sending when processing local webhook */
    protected $sendingGateway = null;

    public function __construct(?Team $team = null)
    {
        $this->team = $team;

        // Only initialize config if not in console mode or if team is explicitly provided
        if ($this->team && ! app()->runningInConsole() && $this->team->hasTwilioConfig())
        {
            // Use team-specific configuration
            $this->config = $this->team->getTwilioConfig();
            $this->client = new Client($this->config['sid'], $this->config['token']);
        } else
        {
            // Use global .env configuration
            $this->config = [
                'sid' => config('services.twilio.sid'),
                'token' => config('services.twilio.token'),
                'sms_from' => config('services.twilio.from'),
                'whatsapp_from' => config('services.twilio.whatsapp_from'),
            ];

            if ($this->config['sid'] && $this->config['token'])
            {
                $this->client = new Client($this->config['sid'], $this->config['token']);
            }
        }
    }

    /**
     * Get default team (either current user's team or null for global config)
     */
    protected function getDefaultTeam()
    {
        if (auth()->check() && auth()->user()->currentTeam)
        {
            return auth()->user()->currentTeam;
        }

        return null;  // Return null to use global .env configuration
    }

    /**
     * Create instance with default team (for app usage, not webhooks)
     */
    public static function forCurrentUser()
    {
        $team = null;
        if (auth()->check() && auth()->user()->currentTeam)
        {
            $team = auth()->user()->currentTeam;
        }

        return new static($team);
    }

    /**
     * Set team for this service instance
     */
    public function setTeam(Team $team)
    {
        $this->team = $team;

        if ($team->hasTwilioConfig())
        {
            $this->config = $team->getTwilioConfig();
            $this->client = new Client($this->config['sid'], $this->config['token']);
        } else
        {
            // Fallback to global config
            $this->config = [
                'sid' => config('services.twilio.sid'),
                'token' => config('services.twilio.token'),
                'sms_from' => config('services.twilio.from'),
                'whatsapp_from' => config('services.twilio.whatsapp_from'),
            ];

            if ($this->config['sid'] && $this->config['token'])
            {
                $this->client = new Client($this->config['sid'], $this->config['token']);
            }
        }

        return $this;
    }

    /**
     * Check if Twilio is properly configured
     */
    public function isConfigured(): bool
    {
        return $this->client !== null;
    }

    /**
     * Get system phone numbers for this team
     */
    public function getSystemPhoneNumbers()
    {
        $numbers = [];

        if (isset($this->config['sms_from']))
        {
            $cleanSms = preg_replace('/[^0-9]/', '', $this->config['sms_from']);
            $numbers[] = $cleanSms;
            $numbers[] = $this->config['sms_from'];
        }

        if (isset($this->config['whatsapp_from']))
        {
            $cleanWhatsapp = preg_replace('/[^0-9]/', '', $this->config['whatsapp_from']);
            $numbers[] = $cleanWhatsapp;
            $numbers[] = $this->config['whatsapp_from'];
            $numbers[] = 'whatsapp:'.$this->config['whatsapp_from'];
            $numbers[] = 'whatsapp:+'.$this->config['whatsapp_from'];
        }

        return array_unique($numbers);
    }

    /**
     * Check if a phone number belongs to the system
     */
    public function isSystemPhoneNumber($phoneNumber)
    {
        $systemNumbers = $this->getSystemPhoneNumbers();
        $cleanNumber = preg_replace('/[^0-9]/', '', $phoneNumber);

        return in_array($phoneNumber, $systemNumbers) || in_array($cleanNumber, $systemNumbers);
    }

    /**
     * Get user information by phone number
     */
    private function getUserByPhone($phoneNumber)
    {
        // Clean the phone number (remove whatsapp: prefix, plus sign, and any non-digits)
        $cleanNumber = preg_replace('/[^0-9]/', '', $phoneNumber);

        // Always try to get user directly by phone (full number)
        $user = User::where('phone', $cleanNumber)->first();
        if ($user)
        {
            return $user;
        }

        // Only try without-country-code for Spanish numbers (34 + 9 digits) to avoid false matches
        if (strlen($cleanNumber) === 11 && str_starts_with($cleanNumber, '34'))
        {
            $withoutCountryCode = substr($cleanNumber, -9);
            $user = User::where('phone', $withoutCountryCode)->first();
            if ($user)
            {
                return $user;
            }
        }

        // If no user found directly, try to find through contact relationship
        $contact = Contact::with(['user.roles', 'user.teams', 'user.currentTeam.settings'])
            ->whereHas('sources', function ($query) use ($cleanNumber)
            {
                $query
                    ->where('source_id', 2)  // Phone source
                    ->where('value', $cleanNumber);
            })->first();

        if ($contact && $contact->user)
        {
            return $contact->user;
        }

        // If still no user found, try to get contact name
        if ($contact)
        {
            return (object) [
                'name' => $contact->name,
                'id' => null,
                'is_contact' => true,
            ];
        }

        return null;
    }

    /**
     * Contact row for this team's WhatsApp number (phone digits or phone source), for per-contact preferences.
     * Must match {@see UserResolverService::findContactByNormalizedPhone} rules so we resolve the same contact
     * the user sees in CRM (e.g. DB phone stored as 9 digits, WhatsApp inbound as 34 + 9 digits).
     */
    private function findTeamContactIdByPhoneDigits(string $cleanDigits, ?int $contactTeamId = null): ?int
    {
        $teamId = $contactTeamId ?? $this->team?->id;
        if ($cleanDigits === '' || $teamId === null)
        {
            return null;
        }

        $id = Contact::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('phone', $cleanDigits)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Check if this is the first message of the day from this contact
     */
    private function isFirstMessageToday($phoneNumber)
    {
        $today = Carbon::today();

        $messageCount = Conversation::where('from', $phoneNumber)
            ->where('direction', 'inbound')
            ->whereDate('created_at', $today)
            ->count();

        // Return true if this is the first message (count = 1, which includes the message just saved)
        return $messageCount === 1;
    }

    /**
     * Send automatic greeting if it's the first message of the day.
     * Returns the greeting text when sent, null otherwise (so caller can persist to agent context).
     */
    private function sendAutoGreeting($phoneNumber): ?string
    {
        if (! $this->isFirstMessageToday($phoneNumber))
        {
            return null;
        }

        $teamId = (int) ($this->team?->id ?? 0);
        $name = $teamId > 0
            ? app(UserResolverService::class)->greetingNameForWhatsAppPhone($teamId, (string) $phoneNumber)
            : null;

        $greeting = $name !== null ? "¡Hola {$name}! 👋" : '¡Hola! 👋';

        try
        {
            $this->sendWhatsApp($phoneNumber, $greeting);
            Log::info("Auto greeting sent to {$phoneNumber}: {$greeting}");

            return $greeting;
        } catch (\Exception $e)
        {
            Log::error("Failed to send auto greeting to {$phoneNumber}: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Persist a WhatsApp user message and assistant reply into agent_conversation_messages
     * so the assistant has context for follow-up messages (web or auto-respond).
     *
     * @param  array<string, mixed>  $replyResponse  Optional full reply from getReply (usage, tool_calls, tool_results).
     */
    private function persistWhatsAppExchangeToAgentContext(string $phone, string $userMessage, string $assistantMessage, array $replyResponse = [], ?int $contextTeamId = null): void
    {
        try
        {
            $userResolver = app(UserResolverService::class);
            $contextService = app(AgentConversationContextService::class);
            $teamId = $contextTeamId ?? ($this->team ? (int) $this->team->id : null);
            $contextUser = $userResolver->resolveUserForConversation($phone, null, $teamId);
            if ($contextUser !== null)
            {
                $contextService->persistMessages(
                    $contextUser->id,
                    $userMessage,
                    $assistantMessage,
                    $replyResponse['routed_to'] ?? null,
                    $replyResponse['usage'] ?? [],
                    $replyResponse['meta'] ?? [],
                    $replyResponse['tool_calls'] ?? [],
                    $replyResponse['tool_results'] ?? [],
                    $teamId,
                    (bool) ($replyResponse['assistant_flow_routing_key_specified'] ?? false),
                    $replyResponse['assistant_flow_routing_key'] ?? null,
                );
            }
        } catch (\Throwable $e)
        {
            Log::warning('Could not persist WhatsApp exchange to agent context: '.$e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $replyResponse
     * @return array<string, mixed>
     */
    private function assistantReplyTokenMetadata(array $replyResponse): array
    {
        $usage = is_array($replyResponse['usage'] ?? null) ? $replyResponse['usage'] : [];
        $tools = $replyResponse['tool_calls'] ?? [];
        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? 0);
        $total = (int) ($usage['total_tokens'] ?? 0);
        if ($total <= 0)
        {
            $total = $prompt + $completion;
        }
        if ($total <= 0)
        {
            return [];
        }

        $priced = McpClientDiscount::apply($prompt, $completion, true);
        $tokenUsage = [
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total,
            'tool_calls' => is_countable($tools) ? count($tools) : 0,
            'tokens_saved' => $priced['tokens_saved'],
        ];
        $model = (string) ($usage['model'] ?? ($replyResponse['meta']['model'] ?? ''));
        if ($model !== '')
        {
            $tokenUsage['model'] = $model;
        }

        return [
            'token_usage' => $tokenUsage,
            'billed_usage' => BilledUsage::capture(
                $this->team?->id,
                $priced['prompt_tokens'],
                $priced['completion_tokens'],
                $priced['tokens_saved'],
                $model !== '' ? $model : null,
            ),
        ];
    }

    public function sendSms($to, $message)
    {
        if (! $this->isConfigured())
        {
            throw new \Exception('Twilio not configured for team: '.($this->team ? $this->team->name : 'No team'));
        }

        try
        {
            // Get the status callback URL for this team
            $statusCallbackUrl = $this->team ? $this->team->getTwilioStatusCallbackUrl() : url(route('whatsapp.status'));

            $twilioMessage = $this->client->messages->create(
                $to,
                [
                    'from' => $this->config['sms_from'],
                    'body' => $message,
                    'statusCallback' => $statusCallbackUrl,
                ],
            );

            // Clean phone numbers before saving to database
            $cleanFrom = preg_replace('/[^0-9]/', '', $this->config['sms_from']);
            $cleanTo = preg_replace('/[^0-9]/', '', $to);

            // Save outbound SMS to database
            Conversation::create([
                'message_sid' => $twilioMessage->sid,
                'channel' => 'sms',
                'from' => $cleanFrom,
                'to' => $cleanTo,
                'body' => $message,
                'status' => 'sent',
                'direction' => 'outbound',
                'user_id' => auth()->id(),
                'team_id' => $this->team ? $this->team->id : null,
                'metadata' => [
                    'twilio_response' => [
                        'sid' => $twilioMessage->sid,
                        'status' => $twilioMessage->status,
                        'date_created' => $twilioMessage->dateCreated->format('Y-m-d H:i:s'),
                    ],
                ],
            ]);

            return $twilioMessage;
        } catch (\Exception $e)
        {
            Log::error('Twilio SMS Error: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Gateway to use for sending (when processing incoming with alternate gateway).
     */
    protected function getSender(): WhatsAppGateway
    {
        return $this->sendingGateway ?? $this;
    }

    /**
     * Cache flag: user was asked "¿Confirmar compra?" after checkout — only then treat SÍ/NO as cart commands.
     */
    private function checkoutPendingCacheKey(string $phoneNumber): string
    {
        $digits = WhatsAppCartSessionKey::fromPhone($phoneNumber);

        return 'whatsapp_checkout_pending:'.$digits;
    }

    private function forgetCheckoutPending(string $phoneNumber): void
    {
        Cache::forget($this->checkoutPendingCacheKey($phoneNumber));
    }

    private function rememberCheckoutPending(string $phoneNumber): void
    {
        Cache::put($this->checkoutPendingCacheKey($phoneNumber), true, now()->addMinutes(45));
    }

    private function hasCheckoutPending(string $phoneNumber): bool
    {
        return (bool) Cache::get($this->checkoutPendingCacheKey($phoneNumber));
    }

    /**
     * Team that owns the WhatsApp inbox (webhook context), not the customer's default team.
     */
    private function resolveCartTeamId(string $phoneNumber): int
    {
        if ($this->team)
        {
            return (int) $this->team->id;
        }

        $user = $this->getUserByPhone($phoneNumber);
        if ($user && ! isset($user->is_contact) && $user->currentTeam)
        {
            return (int) $user->currentTeam->id;
        }

        return 1;
    }

    private function shoppingCarts(): ShoppingCartService
    {
        return app(ShoppingCartService::class);
    }

    /**
     * Normalize short replies (e.g. "SÍ!", "si.") for keyword matching.
     */
    private function normalizeWhatsAppCommandText(string $message): string
    {
        $t = mb_strtolower(trim($message));
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        return trim($t, " \t\n\r\0\x0B!?.¡¿");
    }

    public function sendMessage(string $to, string $message, ?array $metadata = null, ?int $userId = null): mixed
    {
        return $this->sendWhatsApp($to, $message, $metadata, $userId);
    }

    public function sendMedia(string $to, string $mediaPath, ?string $caption = null): bool
    {
        $this->sendWhatsAppWithMedia($to, $mediaPath, 'media', $caption);

        return true;
    }

    public function getQrUrl(): ?string
    {
        return null;
    }

    public function getConnectionStatus(): ?array
    {
        return null;
    }

    public function sendWhatsApp($to, $message, $metadata = null, $userId = null)
    {
        app(WhatsAppCustomerServiceWindow::class)->assertOpen((string) $to);

        $message = WhatsAppOutboundText::sanitize((string) $message);

        if (($this->team?->usesLocalWhatsApp() ?? true) && app()->bound(WhatsAppGateway::class))
        {
            $sender = $this->getSender();
            if ($sender !== $this)
            {
                return $sender->sendMessage($to, $message, $metadata, $userId);
            }

            if ($this->team !== null && $this->team->getWhatsAppServiceBaseUrl() !== '')
            {
                $localGateway = new LocalWhatsAppGateway(
                    $this->team->getWhatsAppServiceBaseUrl(),
                    config('whatsapp.local.webhook_secret'),
                    $this->team->id,
                );

                return $localGateway->sendMessage($to, $message, $metadata, $userId);
            }

            return app(WhatsAppGateway::class)->sendMessage($to, $message, $metadata, $userId);
        }

        $sender = $this->getSender();
        if ($sender !== $this)
        {
            return $sender->sendMessage($to, $message, $metadata, $userId);
        }

        if (! $this->isConfigured())
        {
            throw new \Exception('Twilio not configured for team: '.($this->team ? $this->team->name : 'No team'));
        }

        try
        {
            // Format the numbers with whatsapp: prefix for Twilio
            $formattedTo = 'whatsapp:'.$to;
            $whatsappFromNumber = 'whatsapp:'.$this->config['whatsapp_from'];

            // Get the status callback URL for this team
            $statusCallbackUrl = $this->team ? $this->team->getTwilioStatusCallbackUrl() : url(route('whatsapp.status'));

            $twilioMessage = $this->client->messages->create(
                $formattedTo,
                [
                    'from' => $whatsappFromNumber,
                    'body' => $message,
                    'statusCallback' => $statusCallbackUrl,
                ],
            );

            // Clean phone numbers before saving to database
            $cleanFrom = preg_replace('/[^0-9]/', '', $this->config['whatsapp_from']);
            $cleanTo = preg_replace('/[^0-9]/', '', $to);

            // Prepare metadata
            $messageMetadata = [
                'twilio_response' => [
                    'sid' => $twilioMessage->sid,
                    'status' => $twilioMessage->status,
                    'date_created' => $twilioMessage->dateCreated->format('Y-m-d H:i:s'),
                ],
            ];

            // Merge custom metadata if provided
            if ($metadata)
            {
                $messageMetadata = array_merge($messageMetadata, $metadata);
            }

            // Save outbound message to database
            Conversation::create([
                'message_sid' => $twilioMessage->sid,
                'channel' => 'whatsapp',
                'from' => $cleanFrom,
                'to' => $cleanTo,
                'body' => $message,
                'status' => 'sent',
                'direction' => 'outbound',
                'user_id' => $userId ?? auth()->id(),
                'team_id' => $this->team ? $this->team->id : null,
                'metadata' => $messageMetadata,
            ]);

            return $twilioMessage;
        } catch (\Exception $e)
        {
            Log::error('Twilio WhatsApp Error: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * WhatsApp delivers one photo twice a second apart: a small preview, then the
     * full file, each with its own id. Keep a single inbound row and the larger file.
     *
     * @param  list<array{url?: string, content_type?: string}>  $media
     */
    private function absorbNearDuplicateInboundImage(string $from, string $to, string $body, array $media): ?Conversation
    {
        $incoming = $this->firstImageMediaItem($media);
        if ($incoming === null || strlen($from) < 8 || strlen($to) < 8)
        {
            return null;
        }

        $incomingBytes = $this->localPublicStorageBytes($incoming['url']);
        if ($incomingBytes < 1)
        {
            return null;
        }

        $sibling = Conversation::query()
            ->where('channel', 'whatsapp')
            ->where('direction', 'inbound')
            ->where('from', $from)
            ->where('to', $to)
            ->where('created_at', '>=', now()->subSeconds(20))
            ->orderByDesc('id')
            ->get()
            ->first(function (Conversation $row) use ($body): bool
            {
                if (trim((string) $row->body) !== trim($body))
                {
                    return false;
                }

                return $this->firstImageMediaItem(is_array($row->media) ? $row->media : []) !== null;
            });

        if ($sibling === null)
        {
            return null;
        }

        $existing = $this->firstImageMediaItem(is_array($sibling->media) ? $sibling->media : []);
        $existingBytes = $existing !== null ? $this->localPublicStorageBytes($existing['url']) : 0;
        if ($existingBytes < 1)
        {
            return null;
        }

        $larger = max($incomingBytes, $existingBytes);
        $smaller = min($incomingBytes, $existingBytes);
        if ($smaller < 1 || ($larger / $smaller) < 3)
        {
            return null;
        }

        if ($incomingBytes > $existingBytes)
        {
            $sibling->media = $media;
            $sibling->save();
        }

        return $sibling;
    }

    /**
     * @param  list<array<string, mixed>>  $media
     * @return array{url: string, content_type: string}|null
     */
    private function firstImageMediaItem(array $media): ?array
    {
        foreach ($media as $item)
        {
            if (! is_array($item))
            {
                continue;
            }

            $url = trim((string) ($item['url'] ?? ''));
            $contentType = strtolower(trim((string) ($item['content_type'] ?? '')));
            if ($url !== '' && str_starts_with($contentType, 'image/'))
            {
                return [
                    'url' => $url,
                    'content_type' => $contentType,
                ];
            }
        }

        return null;
    }

    private function localPublicStorageBytes(string $url): int
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || ! str_contains($path, '/storage/'))
        {
            return 0;
        }

        $relative = ltrim(substr($path, strpos($path, '/storage/') + strlen('/storage/')), '/');
        if ($relative === '' || str_contains($relative, '..'))
        {
            return 0;
        }

        $absolute = storage_path('app/public/'.$relative);

        return is_file($absolute) ? (int) filesize($absolute) : 0;
    }

    public function processIncomingMessage($request, ?WhatsAppGateway $gateway = null)
    {
        $this->sendingGateway = $gateway ?? $this;
        try
        {
            $messageSid = $request->input('MessageSid');
            $from = $request->input('From');
            $to = $request->input('To');
            $body = $request->input('Body');
            $numMedia = (int) $request->input('NumMedia', 0);

            // Clean phone numbers by removing whatsapp: prefix and non-numeric characters
            $cleanFrom = preg_replace('/[^0-9]/', '', (string) $from);
            $cleanTo = preg_replace('/[^0-9]/', '', (string) $to);
            $resolvedInboundTeamId = Team::resolveInboundWebhookTeamId($this->team?->id, $cleanTo);
            Log::info('WhatsApp inbound resolved context', [
                'message_sid' => $messageSid,
                'channel_hint_from' => $from,
                'channel_hint_to' => $to,
                'from_digits' => $cleanFrom,
                'to_digits' => $cleanTo,
                'route_team_id' => $this->team?->id,
                'resolved_team_id' => $resolvedInboundTeamId,
            ]);

            if ($cleanFrom === '' && (strpos((string) $from, 'whatsapp') !== false || strpos((string) $to, 'whatsapp') !== false))
            {
                Log::warning('Incoming WhatsApp message ignored: missing or invalid From', ['From' => $from, 'To' => $to]);

                return response()->json(['status' => 'ignored', 'reason' => 'missing_from'], 200);
            }

            // Determine the channel type
            $channel = 'sms';
            if (strpos($from, 'whatsapp:') !== false || strpos($to, 'whatsapp:') !== false)
            {
                $channel = 'whatsapp';
            }

            if ($channel === 'whatsapp' && ($this->team?->usesLocalWhatsApp() ?? false))
            {
                if ($this->team === null || $cleanTo === '' || strlen($cleanTo) < 8)
                {
                    Log::warning('Incoming WhatsApp message ignored: unresolved local route', [
                        'message_sid' => $messageSid,
                        'from' => $cleanFrom,
                        'to' => $cleanTo,
                        'team_id' => $this->team?->id,
                    ]);

                    return response()->json(['status' => 'ignored', 'reason' => 'unresolved_route'], 202);
                }

                if (self::isWhatsAppPing((string) $body, $numMedia))
                {
                    if (! $gateway instanceof LocalWhatsAppGateway || ! $gateway->isConfigured() || empty($messageSid))
                    {
                        return response()->json(['status' => 'ignored', 'reason' => 'missing_ping_route'], 202);
                    }

                    $failure = $gateway->acknowledgePing($cleanFrom, (string) $messageSid);
                    if ($failure !== null)
                    {
                        Log::warning('WhatsApp ping callback failed', ['team_id' => $this->team->id, 'reason' => $failure]);

                        return response()->json(['status' => 'error', 'reason' => $failure], 502);
                    }

                    return response()->json(['status' => 'success', 'ping' => true]);
                }
            }

            if ($channel === 'whatsapp' && $this->team !== null)
            {
                $isBlacklistedSender = app(TeamInboundAssistantPolicy::class)
                    ->isBlacklistedWhatsAppPhone($this->team, $cleanFrom);
                if ($isBlacklistedSender)
                {
                    Log::info('Incoming WhatsApp message ignored: blacklisted sender', [
                        'message_sid' => $messageSid,
                        'from' => $cleanFrom,
                        'to' => $cleanTo,
                        'team_id' => $this->team->id,
                    ]);

                    return response()->json(['status' => 'ignored', 'reason' => 'blacklisted_sender'], 200);
                }
            }

            if ($channel === 'whatsapp' && $resolvedInboundTeamId !== null && strlen($cleanFrom) >= 8)
            {
                \App\Models\Prospect::captureFromWhatsApp($cleanFrom, $resolvedInboundTeamId);
            }

            if (! empty($messageSid))
            {
                $existingConversation = Conversation::query()
                    ->where('message_sid', (string) $messageSid)
                    ->first();
                if ($existingConversation !== null)
                {
                    Log::info('Duplicate incoming message ignored', [
                        'message_sid' => $messageSid,
                        'conversation_id' => $existingConversation->id,
                        'from' => $cleanFrom,
                        'to' => $cleanTo,
                        'team_id' => $resolvedInboundTeamId,
                    ]);

                    return response()->json([
                        'status' => 'success',
                        'conversation_id' => $existingConversation->id,
                        'duplicate' => true,
                    ]);
                }
            }

            // Log the incoming message (body may be empty for voice notes; media holds the audio)
            $bodyPreview = trim((string) $body) !== '' ? $body : ($numMedia > 0 ? '(audio/media)' : '(empty)');
            Log::info("Incoming {$channel} message from {$cleanFrom}: {$bodyPreview}");

            // Process media if present
            $media = [];
            if ($numMedia > 0)
            {
                for ($i = 0; $i < $numMedia; $i++)
                {
                    $mediaUrl = $request->input("MediaUrl{$i}");
                    $contentType = $request->input("MediaContentType{$i}");
                    if (is_string($mediaUrl) && trim($mediaUrl) !== '')
                    {
                        $media[] = [
                            'url' => trim($mediaUrl),
                            'content_type' => is_string($contentType) && trim($contentType) !== '' ? trim($contentType) : 'application/octet-stream',
                        ];
                    }
                }
            }

            if ($media === [])
            {
                // Defensive fallback for non-standard providers that send MediaUrlN without NumMedia.
                foreach (range(0, 9) as $i)
                {
                    $mediaUrl = $request->input("MediaUrl{$i}");
                    if (! is_string($mediaUrl) || trim($mediaUrl) === '')
                    {
                        continue;
                    }
                    $contentType = $request->input("MediaContentType{$i}");
                    $media[] = [
                        'url' => trim($mediaUrl),
                        'content_type' => is_string($contentType) && trim($contentType) !== '' ? trim($contentType) : 'application/octet-stream',
                    ];
                }
            }
            Log::info('WhatsApp inbound media detection', [
                'message_sid' => $messageSid,
                'num_media_input' => $numMedia,
                'media_detected_count' => count($media),
                'media_urls' => array_values(array_filter(array_map(static fn ($item) => $item['url'] ?? null, $media))),
            ]);

            if ($channel === 'whatsapp')
            {
                $absorbed = $this->absorbNearDuplicateInboundImage($cleanFrom, $cleanTo, (string) $body, $media);
                if ($absorbed !== null)
                {
                    Log::info('WhatsApp inbound image collapsed into the recent copy', [
                        'message_sid' => $messageSid,
                        'conversation_id' => $absorbed->id,
                        'from' => $cleanFrom,
                        'to' => $cleanTo,
                    ]);

                    return response()->json([
                        'status' => 'success',
                        'conversation_id' => $absorbed->id,
                        'duplicate' => true,
                    ]);
                }
            }

            $guard = $channel === 'whatsapp' && $resolvedInboundTeamId !== null ? app(WhatsAppAutoReplyGuard::class) : null;
            $profile = $channel === 'whatsapp'
                && $gateway instanceof LocalWhatsAppGateway
                && $this->team !== null
                && $resolvedInboundTeamId === $this->team->id
                && $this->team->shareableWhatsAppNumber() === $cleanTo
                ? $gateway->profileDirective($cleanTo) : [];
            $sharedTeamHandoff = isset($profile['absence']) && $this->team->hasActiveWhatsAppTarget($cleanTo);
            $isMediaPlaceholderBody = preg_match('/^\s*\[(image|imagen|photo|foto|document|documento|video|sticker)\]\s*$/iu', (string) $body) === 1;
            if (! $sharedTeamHandoff && $channel === 'whatsapp' && $media === [] && $isMediaPlaceholderBody && ! $guard?->isDisabled($resolvedInboundTeamId, $cleanFrom))
            {
                Log::warning('WhatsApp inbound media placeholder without retrievable media URL', [
                    'message_sid' => $messageSid,
                    'team_id' => $resolvedInboundTeamId,
                    'body' => (string) $body,
                    'payload_keys' => array_keys($request->all()),
                ]);

                try
                {
                    $this->sendWhatsApp(
                        $cleanFrom,
                        'Recibí un adjunto, pero no llegó el enlace del archivo para procesarlo. Reenviámelo como foto/documento para poder cargarlo automáticamente.',
                    );
                } catch (\Throwable $e)
                {
                    Log::warning('WhatsApp missing-media notice send failed', [
                        'message_sid' => $messageSid,
                        'to' => $cleanFrom,
                        'error' => $e->getMessage(),
                    ]);
                }

                return response()->json([
                    'status' => 'success',
                    'missing_media_url' => true,
                ]);
            }

            // Save incoming message to database (idempotent by message_sid when provided).
            $conversationPayload = [
                'channel' => $channel,
                'from' => $cleanFrom,
                'to' => $cleanTo,
                'body' => $body,
                'status' => 'received',
                'direction' => 'inbound',
                'media' => ! empty($media) ? $media : null,
                'metadata' => $request->except(['_token', 'whatsapp_absence']),
            ];
            if ($sharedTeamHandoff)
            {
                $conversationPayload['metadata']['whatsapp_absence'] = $profile['absence'];
            }

            if ($resolvedInboundTeamId !== null)
            {
                $conversationPayload['team_id'] = $resolvedInboundTeamId;
            }

            try
            {
                if (! empty($messageSid))
                {
                    $conversation = Conversation::firstOrCreate(
                        ['message_sid' => (string) $messageSid],
                        $conversationPayload,
                    );
                } else
                {
                    $conversation = Conversation::create(array_merge(
                        $conversationPayload,
                        ['message_sid' => 'wa_'.uniqid('', true)],
                    ));
                }
            } catch (QueryException $queryException)
            {
                if ((string) $queryException->getCode() !== '23000' || empty($messageSid))
                {
                    throw $queryException;
                }

                $conversation = Conversation::query()
                    ->where('message_sid', (string) $messageSid)
                    ->first();

                if ($conversation === null)
                {
                    throw $queryException;
                }

                Log::warning('Recovered duplicate inbound insert race', [
                    'message_sid' => $messageSid,
                    'conversation_id' => $conversation->id,
                ]);
            }

            if (! $conversation->wasRecentlyCreated)
            {
                return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'duplicate' => true]);
            }

            $skipAutoReply = $sharedTeamHandoff || ($guard?->shouldSkipAutoReply($resolvedInboundTeamId, $conversation) ?? false);
            if ($skipAutoReply && ! $sharedTeamHandoff && $media === [])
            {
                return response()->json([
                    'status' => 'success',
                    'conversation_id' => $conversation->id,
                    'auto_ai_skipped' => 'auto_reply_paused',
                ]);
            }

            if (! $skipAutoReply && $channel === 'whatsapp'
                && ! $this->shouldSkipLinkedPeerAutoReply($request, $cleanFrom)
                && self::isWhatsAppPing((string) $body, $numMedia))
            {
                $this->sendWhatsApp($cleanFrom, 'pong');

                return response()->json([
                    'status' => 'success',
                    'conversation_id' => $conversation->id,
                    'ping' => true,
                ]);
            }

            if (! empty($media))
            {
                $ingestions = [];
                try
                {
                    $ingestions = app(DocumentIngestionService::class)->ingestFromConversationMedia(
                        $conversation,
                        'WhatsApp',
                        ! empty($messageSid) ? (string) $messageSid : null,
                        $resolvedInboundTeamId,
                    );
                    Log::info('WhatsApp document ingestion completed', [
                        'message_sid' => $messageSid,
                        'conversation_id' => $conversation->id,
                        'team_id' => $resolvedInboundTeamId,
                        'ingestions_count' => count($ingestions),
                        'ingestion_ids' => array_values(array_filter(array_map(
                            static fn ($item) => is_object($item) ? (int) ($item->id ?? 0) : 0,
                            $ingestions,
                        ))),
                    ]);
                    $this->persistInboundOcrUsage($conversation, $ingestions);
                } catch (\Throwable $e)
                {
                    Log::warning('Document ingestion failed for inbound media', [
                        'conversation_id' => $conversation->id,
                        'message_sid' => $messageSid,
                        'team_id' => $resolvedInboundTeamId,
                        'error' => $e->getMessage(),
                    ]);
                }

                $part = AssistantSparePartNote::extractPartFromIngestions($ingestions);
                $treatAsSparePartPhoto = $part !== null
                    || AssistantSparePartNote::ingestionsAreUnclassifiedImages($ingestions);
                if ($part !== null)
                {
                    if ($resolvedInboundTeamId !== null)
                    {
                        $part = $this->appendCatalogMatchToSparePart((int) $resolvedInboundTeamId, $part);
                    }

                    $this->persistInternalInboxNote(
                        $cleanFrom,
                        AssistantSparePartNote::inboxBody($part),
                        ['source' => 'assistant_spare_part_ocr'],
                        $cleanTo,
                    );
                } elseif ($treatAsSparePartPhoto)
                {
                    $this->persistInternalInboxNote(
                        $cleanFrom,
                        AssistantSparePartNote::unidentifiedInboxBody(
                            AssistantSparePartNote::ocrTextFromIngestions($ingestions),
                        ),
                        ['source' => 'assistant_spare_part_ocr'],
                        $cleanTo,
                    );
                }

                if (! $skipAutoReply && $channel === 'whatsapp' && ! $this->shouldSkipLinkedPeerAutoReply($request, $cleanFrom) && $this->inboundAssistantMayAutoReply($cleanFrom, $cleanTo))
                {
                    try
                    {
                        if ($treatAsSparePartPhoto)
                        {
                            $this->sendWhatsApp($cleanFrom, AssistantSparePartNote::customerReply());
                        } else
                        {
                            $this->sendWhatsApp(
                                $cleanFrom,
                                $this->buildDocumentIngestionWhatsAppReply($ingestions),
                            );
                        }
                    } catch (\Throwable $e)
                    {
                        Log::warning('Document ingestion acknowledgement send failed', [
                            'conversation_id' => $conversation->id,
                            'to' => $cleanFrom,
                            'team_id' => $resolvedInboundTeamId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return response()->json([
                    'status' => 'success',
                    'conversation_id' => $conversation->id,
                    'document_ingestion' => true,
                    'auto_ai_skipped' => $sharedTeamHandoff ? 'shared_team_handoff' : 'document_ingestion_pending',
                ]);
            }

            Log::info('WhatsApp inbound without media, continuing text pipeline', [
                'message_sid' => $messageSid,
                'conversation_id' => $conversation->id ?? null,
                'team_id' => $resolvedInboundTeamId,
                'body_preview' => mb_substr((string) $body, 0, 120),
            ]);

            $contactTeamId = $resolvedInboundTeamId ?? $this->team?->id;
            if ($channel === 'whatsapp' && $contactTeamId !== null && (int) $contactTeamId > 0)
            {
                $waProfileName = $request->input('WaProfileName');
                $waProfileName = is_string($waProfileName) ? $waProfileName : null;
                if ($waProfileName === null || $waProfileName === '')
                {
                    $fallbackProfile = $request->input('ProfileName');
                    $waProfileName = is_string($fallbackProfile) && $fallbackProfile !== '' ? $fallbackProfile : null;
                }
                app(UserResolverService::class)->linkPhoneToContactInTeam((int) $contactTeamId, $cleanFrom, $waProfileName);

                if ($sharedTeamHandoff)
                {
                    return response()->json([
                        'status' => 'success',
                        'conversation_id' => $conversation->id,
                        'auto_ai_skipped' => 'shared_team_handoff',
                    ]);
                }

                $teamId = (int) $contactTeamId;
                $sheetUser = app(UserResolverService::class)->resolveUserForConversation($cleanFrom, null, $teamId);
                $sheetReply = app(WhatsAppInvoiceSheetImportService::class)->tryHandle((string) $body, $sheetUser, $teamId)
                    ?? app(WhatsAppContactSheetImportService::class)->tryHandle((string) $body, $sheetUser, $teamId)
                    ?? app(WhatsAppTaskSheetImportService::class)->tryHandle((string) $body, $sheetUser, $teamId);
                if ($sheetReply !== null)
                {
                    $this->sendWhatsApp($cleanFrom, $sheetReply);

                    return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'sheet_import' => true]);
                }
            }

            $chatController = null;
            $shouldHandleRegistration = false;
            $linkedPeer = $this->inboundIsLinkedPeer($request);
            if ($channel === 'whatsapp' && $this->team && ! $linkedPeer)
            {
                $chatController = app(\App\Http\Controllers\ChatController::class);
                $shouldHandleRegistration = $chatController->shouldHandleWhatsAppRegistration($cleanFrom, $this->team);
            }

            // Send automatic greeting if it's WhatsApp and first message of the day; persist to agent context
            if ($channel == 'whatsapp' && ! $shouldHandleRegistration && ! $this->shouldSkipLinkedPeerAutoReply($request, $cleanFrom) && $this->inboundAssistantMayAutoReply($cleanFrom, $cleanTo))
            {
                $greetingSent = $this->sendAutoGreeting($cleanFrom);
                if ($greetingSent !== null)
                {
                    $greetingContextTeamId = Team::resolveInboundWebhookTeamId($this->team?->id, $cleanTo);
                    $this->persistWhatsAppExchangeToAgentContext($cleanFrom, $body, $greetingSent, [], $greetingContextTeamId);
                }
            }

            // Send email only when notification is enabled and this is a new client (first inbound from this number)
            $isNewClient = Conversation::where('channel', $channel)
                ->where('direction', 'inbound')
                ->where(function ($q) use ($cleanFrom)
                {
                    $q->where('from', $cleanFrom)->orWhere('from', 'like', $cleanFrom.':%');
                })
                ->count() === 1;
            $notifyEnabled = $this->team && filter_var(
                $this->team->getSetting('notify_new_contact_email', '0'),
                FILTER_VALIDATE_BOOLEAN,
            );
            $notificationEmail = config('services.notifications.email') ?: config('app.notification_email');
            if ($isNewClient && $notifyEnabled && $notificationEmail)
            {
                Mail::to($notificationEmail)->send(new IncomingMessageNotification($conversation));
                Log::info("New contact email notification sent to {$notificationEmail} for from {$cleanFrom}");
            }

            // Automatic AI response: team global setting is master; contact opt-out and blacklist also block.
            $shouldProcessAutoAi = $channel === 'whatsapp' && ! $this->shouldSkipLinkedPeerAutoReply($request, $cleanFrom) && $this->inboundAssistantMayAutoReply($cleanFrom, $cleanTo);

            if ($shouldHandleRegistration && $chatController !== null)
            {
                $registrationTeam = $this->team;
                if ($registrationTeam === null && $resolvedInboundTeamId !== null)
                {
                    $registrationTeam = Team::find($resolvedInboundTeamId);
                }

                $registrationResponse = $chatController->processRegistration(
                    $cleanFrom,
                    (string) $body,
                    $this->getSender() !== $this ? $this->getSender() : null,
                    $registrationTeam,
                );

                if ($registrationResponse !== null)
                {
                    return response()->json([
                        'status' => ($registrationResponse['success'] ?? true) ? 'success' : 'error',
                        'conversation_id' => $conversation->id,
                        'registration' => (bool) ($registrationResponse['success'] ?? true),
                        'registration_handoff' => (bool) ($registrationResponse['handoff'] ?? false),
                    ]);
                }
            }

            // Cart keywords always win over the LLM (including "Ver carrito").
            // addToCartCommand already ignores agenda phrases such as "agregar cita".
            if ($channel == 'whatsapp' && ! $this->shouldSkipLinkedPeerAutoReply($request, $cleanFrom))
            {
                $cartResponse = $this->processCartCommands($cleanFrom, $body);
                if ($cartResponse)
                {
                    return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'cart_processed' => true]);
                }
            }

            // Check if this is part of a registration process
            if ($channel == 'whatsapp')
            {
                if ($shouldProcessAutoAi)
                {
                    // Detect user intent first, then route to the most relevant flow.
                    $detectedIntent = $this->detectWhatsAppIntent((string) $body);

                    if ($detectedIntent === 'product')
                    {
                        $productResponse = $this->processProductCommands($cleanFrom, $body);
                        if ($productResponse)
                        {
                            return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'product_processed' => true]);
                        }
                    }

                    if ($detectedIntent === 'service')
                    {
                        $serviceResponse = $this->processServiceCommands($cleanFrom, $body);
                        if ($serviceResponse)
                        {
                            return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'service_processed' => true]);
                        }
                    }

                    if ($detectedIntent === 'demo')
                    {
                        $demoResponse = $this->processDemoCommand($cleanFrom, $body);
                        if ($demoResponse)
                        {
                            return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'demo_processed' => true]);
                        }
                    }

                    if ($detectedIntent === 'qr')
                    {
                        $qrResponse = $this->processQrCommand($cleanFrom, $body);
                        if ($qrResponse)
                        {
                            return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'qr_processed' => true]);
                        }
                    }
                }
            }
            if ($shouldProcessAutoAi)
            {
                try
                {
                    if (trim((string) $body) === '')
                    {
                        // Empty inbound messages (common for some Baileys event types) should not trigger AI.
                        return response()->json(['status' => 'success', 'conversation_id' => $conversation->id, 'auto_ai_skipped' => 'empty_body']);
                    }

                    $teamNumber = $this->team ? preg_replace('/[^0-9]/', '', (string) $this->team->getWhatsAppFrom()) : null;

                    $historyQuery = Conversation::where('channel', 'whatsapp')
                        ->where(function ($query) use ($cleanFrom)
                        {
                            $query
                                ->where('from', $cleanFrom)
                                ->orWhere('to', $cleanFrom);
                        });

                    if ($teamNumber !== null && $teamNumber !== '')
                    {
                        $historyQuery->where(function ($query) use ($teamNumber)
                        {
                            $query
                                ->where('from', $teamNumber)
                                ->orWhere('to', $teamNumber)
                                ->orWhere('from', 'like', $teamNumber.':%')
                                ->orWhere('to', 'like', $teamNumber.':%');
                        });
                    }

                    $history = $historyQuery
                        ->orderBy('created_at', 'desc')
                        ->limit(10)
                        ->get()
                        ->sortBy('created_at')
                        ->values()
                        ->toArray();
                    $history = $this->rejectInternalOnlyHistory($history);

                    $replyService = app(\App\Services\ChatAssistantReplyService::class);
                    $assistantTeamId = Team::resolveInboundWebhookTeamId($this->team?->id, $cleanTo);
                    $withTools = $assistantTeamId !== null;
                    $contextUser = app(UserResolverService::class)->resolveUserForConversation(
                        $cleanFrom,
                        null,
                        $assistantTeamId,
                    );
                    $contextContactId = $assistantTeamId !== null
                        ? $this->resolveInboundContextContactId((int) $assistantTeamId, $cleanFrom)
                        : null;

                    if ($contextUser !== null && $assistantTeamId !== null && trim((string) $body) !== '')
                    {
                        $waSlash = app(AdminProactiveOutreachSlashDispatcher::class)->tryWhatsAppInbound(
                            (string) $body,
                            $contextUser,
                            (int) $assistantTeamId,
                        );
                        if ($waSlash !== null)
                        {
                            $this->sendWhatsApp($cleanFrom, $waSlash['whatsapp_reply']);

                            return response()->json([
                                'status' => 'success',
                                'conversation_id' => $conversation->id,
                                'auto_ai' => 'admin_proactive_outreach_slash',
                            ]);
                        }

                        $waInsightSlash = app(PerformanceInsightSlashDispatcher::class)->tryWhatsAppInbound(
                            (string) $body,
                            $contextUser,
                            (int) $assistantTeamId,
                        );
                        if ($waInsightSlash !== null)
                        {
                            $this->sendWhatsApp($cleanFrom, $waInsightSlash['whatsapp_reply']);

                            return response()->json([
                                'status' => 'success',
                                'conversation_id' => $conversation->id,
                                'auto_ai' => 'performance_insight_slash',
                            ]);
                        }
                    }

                    $asksAboutOwnAccount = false;
                    if ($assistantTeamId !== null && trim((string) $body) !== '')
                    {
                        $assistantTeam = Team::withoutGlobalScopes()->find((int) $assistantTeamId);
                        $asksAboutOwnAccount = $assistantTeam !== null
                            && app(InboxProductOnboardingService::class)->asksAboutOwnAccount((string) $body);
                        if ($assistantTeam !== null && ! $asksAboutOwnAccount)
                        {
                            $onboardingReply = app(SystemOnboardingWhatsAppService::class)->tryHandleInbound(
                                $assistantTeam,
                                $cleanFrom,
                                (string) $body,
                            );
                            if ($onboardingReply !== null)
                            {
                                $mediaPath = (string) ($onboardingReply['media_path'] ?? '');
                                if ($mediaPath !== '')
                                {
                                    try
                                    {
                                        $this->sendMedia($cleanFrom, $mediaPath, null);
                                    } catch (\Throwable $e)
                                    {
                                        Log::warning('System onboarding inbound media send failed', [
                                            'team_id' => $assistantTeamId,
                                            'from' => $cleanFrom,
                                            'path' => $mediaPath,
                                            'error' => $e->getMessage(),
                                        ]);
                                    }
                                }

                                $replyText = trim((string) ($onboardingReply['message'] ?? ''));
                                if ($replyText !== '')
                                {
                                    $this->sendWhatsApp($cleanFrom, $replyText);
                                }

                                return response()->json([
                                    'status' => 'success',
                                    'conversation_id' => $conversation->id,
                                    'auto_ai' => 'system_onboarding_interactive',
                                ]);
                            }

                            $productOnboarding = app(InboxProductOnboardingService::class)->tryHandleInbound(
                                $assistantTeam,
                                $cleanFrom,
                                (string) $body,
                            );
                            if ($productOnboarding !== null)
                            {
                                $productReply = trim((string) ($productOnboarding['message'] ?? ''));
                                if ($productReply !== '')
                                {
                                    $this->sendWhatsApp($cleanFrom, $productReply);
                                }

                                return response()->json([
                                    'status' => 'success',
                                    'conversation_id' => $conversation->id,
                                    'auto_ai' => 'idoneo_product_onboarding',
                                ]);
                            }
                        }
                    }

                    $forcedFlowRoutingKey = $asksAboutOwnAccount
                        ? 'hosting:assistant_hosting'
                        : $this->resolveForcedFlowRoutingKeyForWhatsApp($history, (string) $body);
                    if ($forcedFlowRoutingKey === null && $contextContactId !== null)
                    {
                        $forcedFlowRoutingKey = Contact::withoutGlobalScopes()
                            ->find((int) $contextContactId)
                            ?->inboundChatAssistantPromptKey();
                    }
                    $flowAppendix = null;
                    $flowSession = null;
                    $automationRunner = app(AssistantAutomationRunner::class);
                    $profileRoute = $profile !== [] && $assistantTeamId === $this->team?->id && ! $asksAboutOwnAccount
                        && ! app(AssistantToolIntentPromptService::class)->matchesFlowReset((string) $body)
                        ? $automationRunner->whatsAppProfileRoute($this->team, $profile) : [];
                    if (isset($profileRoute['prompt_key']))
                    {
                        $forcedFlowRoutingKey = $profileRoute['prompt_key'];
                    } elseif ($assistantTeamId !== null)
                    {
                        $automationSlug = $automationRunner->resolveSlugFromMessage(
                            (string) $body,
                            (int) $assistantTeamId,
                            \App\Models\Automation::CHANNEL_WHATSAPP,
                        );
                        $flowContext = $automationRunner->resolveFlowContext(
                            (int) $assistantTeamId,
                            \App\Models\Automation::CHANNEL_WHATSAPP,
                            (string) $body,
                            'wa:'.(string) $cleanFrom,
                            $automationSlug,
                            $profileRoute['automation_id'] ?? null,
                            $forcedFlowRoutingKey,
                        );
                        if (! empty($flowContext['completed']))
                        {
                            // Fall through with a short completion style via forced null and appendix
                            $forcedFlowRoutingKey = null;
                            $flowAppendix = __('El usuario completó el embudo conversacional. Agradecé brevemente y ofrecé ayuda adicional.');
                        } else
                        {
                            $forcedFlowRoutingKey = $flowContext['prompt_key'] ?? $forcedFlowRoutingKey;
                            $flowAppendix = $flowContext['appendix'] ?? null;
                            $flowSession = $flowContext['session'] ?? null;
                        }
                    }
                    if ($asksAboutOwnAccount)
                    {
                        $forcedFlowRoutingKey = 'hosting:assistant_hosting';
                        $flowAppendix = null;
                        $flowSession = null;
                    }
                    if (app(\App\Services\AssistantToolIntentPromptService::class)->matchesFlowReset((string) $body))
                    {
                        $forcedFlowRoutingKey = null;
                        $flowAppendix = null;
                        $flowSession = null;
                        if ($contextContactId !== null)
                        {
                            Contact::withoutGlobalScopes()
                                ->find((int) $contextContactId)
                                ?->pinInboundChatAssistantPrompt(null);
                        }
                    }
                    $replyResponse = $replyService->getReply(
                        $body,
                        $history,
                        $assistantTeamId,
                        $withTools,
                        $contextUser?->id,
                        $cleanFrom,
                        $forcedFlowRoutingKey,
                        $contextContactId !== null ? (int) $contextContactId : null,
                        false,
                        \App\Services\Assistant\AssistantActorContextService::CHANNEL_WHATSAPP,
                        false,
                        $flowAppendix,
                    );

                    if ($flowSession !== null)
                    {
                        app(\App\Services\AssistantAutomationRunner::class)->markFlowAwaitingReply($flowSession);
                    }

                    $toolResults = is_array($replyResponse['tool_results'] ?? null) ? $replyResponse['tool_results'] : [];

                    $agentHistory = ($contextUser !== null && $assistantTeamId !== null)
                        ? app(AgentConversationContextService::class)->getHistoryForPrompt(
                            $contextUser->id,
                            AgentConversationContextService::DEFAULT_HISTORY_LIMIT,
                            (int) $assistantTeamId,
                        )
                        : [];
                    $statusHistory = $agentHistory !== [] ? $agentHistory : $this->conversationRowsToPromptHistory($history);
                    $serverTaskApply = ($contextUser !== null && $assistantTeamId !== null)
                        ? app(\App\Services\Assistant\AssistantInboundTaskStatusService::class)->tryApplyFromUserMessage(
                            $contextUser,
                            (int) $assistantTeamId,
                            (string) $body,
                            $statusHistory,
                            $toolResults,
                        )
                        : null;

                    if ($serverTaskApply !== null)
                    {
                        $toolResults[] = $serverTaskApply['tool_result'];
                        $replyResponse['tool_results'] = $toolResults;
                    }

                    $serverContactApply = ($contextUser !== null && $assistantTeamId !== null)
                        ? app(\App\Services\Assistant\AssistantInboundContactCreationService::class)->tryApplyFromUserMessage(
                            $contextUser,
                            (int) $assistantTeamId,
                            (string) $body,
                            $toolResults,
                        )
                        : null;

                    if ($serverContactApply !== null)
                    {
                        $toolResults[] = $serverContactApply['tool_result'];
                        $replyResponse['tool_results'] = $toolResults;
                    }

                    $serverCategoryApply = $assistantTeamId !== null
                        ? app(\App\Services\Assistant\AssistantInboundCategoryAssignmentService::class)->tryApplyFromUserMessage(
                            $contextUser,
                            (int) $assistantTeamId,
                            (string) $body,
                            $forcedFlowRoutingKey,
                            $contextContactId !== null ? (int) $contextContactId : null,
                            $cleanFrom,
                            $toolResults,
                        )
                        : null;

                    if ($serverCategoryApply !== null)
                    {
                        foreach ($serverCategoryApply['tool_results'] as $categoryToolResult)
                        {
                            $toolResults[] = $categoryToolResult;
                        }
                        $replyResponse['tool_results'] = $toolResults;
                    }

                    if ($replyResponse['success'] ?? false)
                    {
                        $aiMessage = $replyResponse['text'] ?? '';
                        if ($serverTaskApply !== null)
                        {
                            $task = Task::withoutGlobalScopes()->find($serverTaskApply['update']['task_id']);
                            $status = TaskStatus::query()->find($serverTaskApply['update']['status_id']);
                            $title = $task?->title ?? 'Tarea';
                            $label = $status?->translated_name ?? $serverTaskApply['update']['status_name'];
                            $aiMessage = '✅ Listo. La tarea "'.$title.'" quedó en '.$label.'.';
                        } elseif ($serverContactApply !== null)
                        {
                            $aiMessage = $serverContactApply['whatsapp_reply'];
                        } else
                        {
                            $aiMessage = app(\App\Services\Assistant\AssistantInboundContactCreationService::class)
                                ->applyContactOnlyReplyIfApplicable((string) $body, $toolResults, (string) $aiMessage);
                        }

                        $categoryNames = array_values(array_unique(array_merge(
                            app(AssistantToolsService::class)->pullInternalCategoryAssignments(),
                            AssistantCategoryAssignmentNote::extractCategoryNames((string) $aiMessage),
                            AssistantCategoryAssignmentNote::extractCategoryNamesFromToolResults($toolResults),
                        )));
                        $customerMessage = AssistantCategoryAssignmentNote::stripFromCustomerText((string) $aiMessage);

                        if ($categoryNames !== [])
                        {
                            $this->persistInternalInboxNote(
                                $cleanFrom,
                                AssistantCategoryAssignmentNote::inboxBody($categoryNames),
                                $customerMessage === '' ? $this->assistantReplyTokenMetadata($replyResponse) : null,
                                $cleanTo,
                            );
                        }

                        if (trim($customerMessage) !== '')
                        {
                            $this->sendWhatsApp($cleanFrom, $customerMessage, $this->assistantReplyTokenMetadata($replyResponse));
                            $this->persistWhatsAppExchangeToAgentContext($cleanFrom, $body, $customerMessage, $replyResponse, $assistantTeamId);
                            app(AgentConversationContextService::class)->persistCommittedFlowOnContact(
                                $contextContactId !== null ? (int) $contextContactId : null,
                                $replyResponse,
                            );

                            Log::info("Auto AI response sent to {$cleanFrom}: ".\Illuminate\Support\Str::limit($customerMessage, 100));
                            $this->maybeSendCollectionPaymentLinksFollowUp(
                                $cleanFrom,
                                $assistantTeamId,
                                $contextContactId !== null ? (int) $contextContactId : null,
                                $forcedFlowRoutingKey,
                                (string) $body,
                                $customerMessage,
                            );
                        } elseif ($categoryNames !== [])
                        {
                            Log::info('Auto AI tagged contact without customer reply', [
                                'from' => $cleanFrom,
                                'categories' => $categoryNames,
                            ]);
                        } else
                        {
                            $this->sendWhatsApp($cleanFrom, 'Recibi tu mensaje, pero no pude generar respuesta en este intento. Enviamelo de nuevo por favor.');
                            Log::warning('Auto AI response was empty', ['from' => $cleanFrom, 'team_id' => $assistantTeamId]);
                        }
                    } else
                    {
                        Log::warning('Failed to get AI response: '.($replyResponse['message'] ?? 'Unknown error'));
                        $this->sendWhatsApp($cleanFrom, 'Recibi tu mensaje, pero tuve un problema temporal para responder. Enviamelo de nuevo por favor.');
                    }
                } catch (\Throwable $e)
                {
                    Log::error('Error in auto AI response: '.$e->getMessage(), [
                        'exception' => $e,
                    ]);
                    try
                    {
                        $this->sendWhatsApp($cleanFrom, 'Recibi tu mensaje, pero tuve un problema temporal para responder. Enviamelo de nuevo por favor.');
                    } catch (\Throwable $sendError)
                    {
                        Log::error('Fallback WhatsApp send after AI error failed: '.$sendError->getMessage(), [
                            'from' => $cleanFrom,
                        ]);
                    }
                }
            }

            return response()->json(['status' => 'success', 'conversation_id' => $conversation->id]);
        } catch (\Exception $e)
        {
            Log::error('Error processing incoming message: '.$e->getMessage());

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        } finally
        {
            $this->sendingGateway = null;
        }
    }

    private function inboundIsLinkedPeer($request): bool
    {
        $peerTeamId = $request->input('peer_linked_team_id');

        return is_numeric($peerTeamId) && (int) $peerTeamId > 0;
    }

    /**
     * Another team's connected WhatsApp is a person unless that team has a bot that would answer us.
     */
    private function shouldSkipLinkedPeerAutoReply($request, string $fromPhone): bool
    {
        if (! $this->inboundIsLinkedPeer($request) || $this->team === null)
        {
            return false;
        }

        $peerTeamId = (int) $request->input('peer_linked_team_id');

        return app(TeamInboundAssistantPolicy::class)
            ->shouldSkipLinkedPeerAutoReply($this->team, $fromPhone, $peerTeamId > 0 ? $peerTeamId : null);
    }

    private function resolveInboundContextContactId(int $teamId, string $fromPhone): ?int
    {
        return app(UserResolverService::class)
            ->findContactInTeamByPhone($teamId, $fromPhone)
            ?->id;
    }

    public static function isWhatsAppPing(string $body, int $numMedia): bool
    {
        return $numMedia === 0 && preg_match('/^\s*\/ping\s*$/iu', $body) === 1;
    }

    private function inboundAssistantMayAutoReply(string $fromPhone, ?string $toPhone = null): bool
    {
        if ($this->team === null)
        {
            return false;
        }

        $assistantTeamId = Team::resolveInboundWebhookTeamId($this->team->id, $toPhone);
        $inboundUser = app(UserResolverService::class)->resolveUserForConversation(
            $fromPhone,
            null,
            $assistantTeamId,
        );

        return app(TeamInboundAssistantPolicy::class)->allowsWhatsAppAutoReply(
            $this->team,
            $inboundUser,
            $assistantTeamId,
            $fromPhone,
        );
    }

    /**
     * @param  array<int, mixed>  $ingestions
     */
    private function buildDocumentIngestionWhatsAppReply(array $ingestions): string
    {
        if ($ingestions === [])
        {
            return 'Recibi tu documento. Lo estoy procesando y podes seguir el estado en Ver documentos.';
        }

        $lines = [
            'Recibi tu documento y ya lo procesé. Esto detecté:',
            '',
        ];

        foreach ($ingestions as $index => $ingestion)
        {
            if (! is_object($ingestion))
            {
                continue;
            }

            $extracted = is_array($ingestion->extracted_data ?? null) ? $ingestion->extracted_data : [];
            $name = trim((string) ($extracted['name'] ?? ''));
            $title = trim((string) ($extracted['title'] ?? ''));
            $company = trim((string) ($extracted['company'] ?? ''));
            $website = trim((string) ($extracted['website'] ?? ''));
            $email = isset($extracted['emails'][0]) ? (string) $extracted['emails'][0] : '';
            $phone = isset($extracted['phones'][0]) ? (string) $extracted['phones'][0] : '';
            $typeLabel = $this->translateDocumentTypeLabel((string) ($ingestion->document_type ?? 'unknown'));

            $lines[] = ($index + 1).') Documento';
            $lines[] = '   - Tipo: '.$typeLabel;
            if ($name !== '')
            {
                $lines[] = '   - Nombre: '.$name;
            }
            if ($title !== '')
            {
                $lines[] = '   - Cargo: '.$title;
            }
            if ($company !== '')
            {
                $lines[] = '   - Empresa: '.$company;
            }
            if ($website !== '')
            {
                $lines[] = '   - Web: '.$website;
            }
            if ($email !== '')
            {
                $lines[] = '   - Email: '.$email;
            }
            if ($phone !== '')
            {
                $lines[] = '   - Teléfono: '.$phone;
            }
            $createdRecordUrl = $this->resolveCreatedRecordUrl($ingestion);
            $createdInvoiceNumber = $this->resolveCreatedInvoiceNumber($ingestion);
            if ($createdInvoiceNumber !== null)
            {
                $lines[] = '   - Factura creada: '.$createdInvoiceNumber;
                if ($createdRecordUrl !== null)
                {
                    $lines[] = '   - Link: '.$createdRecordUrl;
                }
            } elseif ($createdRecordUrl !== null)
            {
                $lines[] = '   - Registro creado: '.$createdRecordUrl;
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function translateDocumentTypeLabel(string $documentType): string
    {
        return match ($documentType)
        {
            'business_card' => 'Tarjeta personal',
            'invoice' => 'Factura',
            'payment_proof' => 'Comprobante de pago',
            default => 'Sin clasificar',
        };
    }

    private function resolveCreatedRecordUrl(object $ingestion): ?string
    {
        $entityType = (string) ($ingestion->entity_type ?? '');
        $entityId = (int) ($ingestion->entity_id ?? 0);
        if ($entityType === '' || $entityId <= 0)
        {
            return null;
        }

        if ($entityType === Contact::class)
        {
            return route('contact.show', $entityId);
        }

        if ($entityType === \App\Models\Invoice::class)
        {
            return route('invoice.show', $entityId);
        }

        if ($entityType === \App\Models\Payment::class)
        {
            return route('payments.show', $entityId);
        }

        return null;
    }

    private function resolveCreatedInvoiceNumber(object $ingestion): ?string
    {
        $entityType = (string) ($ingestion->entity_type ?? '');
        $entityId = (int) ($ingestion->entity_id ?? 0);
        if ($entityType !== Invoice::class || $entityId <= 0)
        {
            return null;
        }

        $invoiceNumber = Invoice::withoutGlobalScopes()
            ->whereKey($entityId)
            ->value('number');

        if (! is_string($invoiceNumber) || trim($invoiceNumber) === '')
        {
            return null;
        }

        return trim($invoiceNumber);
    }

    /**
     * Send WhatsApp message using a template
     *
     * @param  string  $to  Recipient phone number (without whatsapp: prefix)
     * @param  string  $templateName  The name of the approved template
     * @param  array  $parameters  Template parameters
     * @return \Twilio\Rest\Api\V2010\Account\MessageInstance
     */
    public function sendWhatsAppTemplate($to, $templateName, $parameters = [])
    {
        app(WhatsAppCustomerServiceWindow::class)->assertOpen((string) $to);

        if (! $this->isConfigured())
        {
            throw new \Exception('Twilio not configured for team: '.($this->team ? $this->team->name : 'No team'));
        }

        try
        {
            // Format the numbers with whatsapp: prefix
            $formattedTo = 'whatsapp:'.$to;
            $whatsappFromNumber = 'whatsapp:'.$this->config['whatsapp_from'];

            // Get the status callback URL for this team
            $statusCallbackUrl = $this->team ? $this->team->getTwilioStatusCallbackUrl() : url(route('whatsapp.status'));

            // Prepare template parameters
            $contentSid = null;
            $contentVariables = null;

            if (! empty($parameters))
            {
                $contentVariables = json_encode(['1' => $parameters]);
            }

            // Create message with template
            $twilioMessage = $this->client->messages->create(
                $formattedTo,
                [
                    'from' => $whatsappFromNumber,
                    'statusCallback' => $statusCallbackUrl,
                    'contentSid' => $templateName,
                    'contentVariables' => $contentVariables,
                ],
            );

            // Clean phone numbers before saving to database
            $cleanFrom = preg_replace('/[^0-9]/', '', $this->config['whatsapp_from']);
            $cleanTo = preg_replace('/[^0-9]/', '', $to);

            // Save outbound message to database
            Conversation::create([
                'message_sid' => $twilioMessage->sid,
                'channel' => 'whatsapp',
                'from' => $cleanFrom,
                'to' => $cleanTo,
                'body' => "Template: {$templateName}",
                'status' => 'sent',
                'direction' => 'outbound',
                'user_id' => auth()->id(),
                'team_id' => $this->team ? $this->team->id : null,
                'metadata' => [
                    'twilio_response' => [
                        'sid' => $twilioMessage->sid,
                        'status' => $twilioMessage->status,
                        'date_created' => $twilioMessage->dateCreated->format('Y-m-d H:i:s'),
                    ],
                    'template' => [
                        'name' => $templateName,
                        'parameters' => $parameters,
                    ],
                ],
            ]);

            return $twilioMessage;
        } catch (\Exception $e)
        {
            Log::error('Twilio WhatsApp Template Error: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Process service-related commands from WhatsApp messages
     */
    public function processServiceCommands($phoneNumber, $message)
    {
        try
        {
            // Clean and normalize the message
            $normalizedMessage = strtolower(trim($message));

            // Skip if this is a cart command (comprar, contratar, etc.)
            if (preg_match('/^(comprar|contratar|compra|contrata|carrito|checkout|finalizar|pagar|cerrar|vaciar|quitar|eliminar|sacar|restar|borrar|agregar|añadir)/i', $normalizedMessage))
            {
                return null;
            }

            // Find user by phone number
            $user = $this->getUserByPhone($phoneNumber);
            if (! $user || isset($user->is_contact))
            {
                // User not found or is just a contact, skip service processing
                return null;
            }

            // Get the user's contact for enterprises
            $contact = Contact::where('user_id', $user->id)->first();
            if (! $contact)
            {
                return null;
            }

            // Check if message contains service-related keywords
            $serviceKeywords = [
                'servicio',
                'service',
                'hosting',
                'dominio',
                'domain',
                'web',
                'desarrollo',
                'development',
                'mantenimiento',
                'maintenance',
                'soporte',
                'support',
                'backup',
                'ssl',
                'certificado',
                'renovar',
                'renew',
                'vence',
                'expires',
                'caducidad',
            ];

            $containsServiceKeyword = false;
            foreach ($serviceKeywords as $keyword)
            {
                if (strpos($normalizedMessage, $keyword) !== false)
                {
                    $containsServiceKeyword = true;
                    break;
                }
            }

            // Check for service reporting patterns
            $isServiceReport = (
                preg_match('/mi\s+(servicio|hosting|dominio|web)/i', $message) ||
                preg_match('/(tengo|necesito|quiero|contratar)\s+(un\s+)?(servicio|hosting|dominio)/i', $message) ||
                preg_match('/(vence|expira|caduca)\s+(mi|el)/i', $message) ||
                preg_match('/información\s+de\s+(mi\s+)?(servicio|hosting|dominio)/i', $message)
            );

            if (! $containsServiceKeyword && ! $isServiceReport)
            {
                return null;
            }

            // Get user's enterprises to check existing services
            $enterprises = $contact->enterprises()->get();
            $responseMessage = '';

            if ($enterprises->isEmpty())
            {
                $responseMessage = "Veo que estás preguntando sobre servicios. Actualmente no tienes empresas registradas en nuestro sistema.\n\n";
                $responseMessage .= "Para consultar sobre nuevos servicios o registrar tu empresa, puedes:\n";
                $responseMessage .= "• Contactarnos a través de: https://revisionalpha.com/contactenos\n";
                $responseMessage .= '• O déjanos más detalles aquí y te ayudaremos.';
            } else
            {
                $responseMessage = "📋 *Información de tus servicios:*\n\n";
                $catalog = app(SubscriptionCatalogText::class);

                foreach ($enterprises as $enterprise)
                {
                    $responseMessage .= "🏢 *{$enterprise->name}*\n";
                    $code = trim((string) $enterprise->code);
                    $subscriptions = $code === ''
                        ? collect()
                        : ServiceSync::query()
                            ->where('team_id', $enterprise->team_id)
                            ->where('customer_id', $code)
                            ->get();

                    if ($subscriptions->isNotEmpty())
                    {
                        $responseMessage .= $catalog->grouped($subscriptions)."\n\n";

                        continue;
                    }

                    $services = Service::where('enterprise_id', $enterprise->id)
                        ->with(['category', 'currency'])
                        ->orderBy('next_billing', 'asc')
                        ->get();

                    $responseMessage .= $catalog->groupedServices($services)."\n\n";
                }

                // Add helpful information
                $responseMessage .= "💡 *¿Necesitas ayuda?*\n";

                $responseMessage .= "• Área de clientes: https://revisionalpha.com/login\n";
                $responseMessage .= "• Soporte: https://revisionalpha.com/contactenos\n";
                $responseMessage .= '• O puedes escribirme aquí para consultas rápidas 😊';
            }

            // Send the response
            $this->sendWhatsApp($phoneNumber, $responseMessage);

            // Log the service inquiry
            Log::info('Service inquiry processed for user', [
                'phone' => $phoneNumber,
                'user_id' => $user->id,
                'enterprises_count' => $enterprises->count(),
                'message_preview' => substr($message, 0, 50),
            ]);

            return ['success' => true, 'message' => 'Service information sent'];
        } catch (\Exception $e)
        {
            Log::error('Error processing service commands: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Process product-related commands from WhatsApp messages
     */
    public function processProductCommands($phoneNumber, $message)
    {
        try
        {
            // Clean and normalize the message (ASCII so "catálogo" matches "catalogo")
            $normalizedMessage = strtolower(trim(\Illuminate\Support\Str::ascii($message)));

            // Cart-remove phrases (handled in processCartCommands first); never send catalog for these.
            if (preg_match('/^(quitar|eliminar|sacar|restar|borrar)\s+/iu', $normalizedMessage) === 1)
            {
                return null;
            }

            // Add-to-cart phrases (agregar/añadir); "carrito" in "al carrito" must not trigger catalog alone.
            if (preg_match('/^(agregar|añadir)\s+/iu', $normalizedMessage) === 1)
            {
                return null;
            }

            // Only an explicit catalog browse dumps a reply here. "Catálogo" with 18k SKUs
            // must not list every product — show categories and ask what they need.
            // Mentions of comprar/carrito/pedido go to cart commands or the assistant.
            if (preg_match('/^(ver\s+(el\s+)?)?(catalogo|productos?)(\s+completo)?[[:punct:]\s]*$/u', $normalizedMessage) !== 1)
            {
                return null;
            }

            $catalogMessage = $this->sendProductCatalog($phoneNumber);

            // Log the product inquiry
            Log::info('Product inquiry processed', [
                'phone' => $phoneNumber,
                'message_preview' => substr($message, 0, 50),
            ]);

            return ['success' => true, 'message' => $catalogMessage];
        } catch (\Exception $e)
        {
            Log::error('Error processing product commands: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Send product catalog via WhatsApp
     */
    private function sendProductCatalog($phoneNumber)
    {
        try
        {
            $teamId = $this->resolveCartTeamId($phoneNumber);

            $catalogQuery = \App\Models\Product::withoutGlobalScope('team')
                ->where('team_id', $teamId)
                ->active()
                ->whatsAppEnabled();

            $total = (clone $catalogQuery)->count();

            if ($total < 1)
            {
                $message = "📦 *Catálogo de Productos*\n\n";
                $message .= "Actualmente no hay productos disponibles.\n\n";
                $message .= '📞 Contacta a soporte: https://revisionalpha.com/contactenos';

                $this->sendWhatsApp($phoneNumber, $message);

                return $message;
            }

            $categoryRows = (clone $catalogQuery)
                ->selectRaw('category_id, COUNT(*) as products_count')
                ->groupBy('category_id')
                ->orderByDesc('products_count')
                ->limit(12)
                ->get();

            $categoryNames = \App\Models\Category::query()
                ->whereIn('id', $categoryRows->pluck('category_id')->filter())
                ->pluck('name', 'id');

            $message = "🛍️ *Catálogo*\n\n";
            $message .= 'Tenemos *'.number_format($total, 0, ',', '.').'* productos. No te mando la lista entera por acá.';
            $message .= "\n\nDecime qué buscás: pieza, marca o auto (ej. *bujía Gol*, *filtro de aceite*).\n\n";
            $message .= "📂 *Categorías:*\n";

            foreach ($categoryRows as $row)
            {
                $categoryName = $categoryNames[$row->category_id] ?? __('Sin categoría');
                $message .= '• '.$categoryName.' ('.(int) $row->products_count.")\n";
            }

            $message .= "\n🛒 Después escribí el nombre y te muestro 3 o 4 opciones con precio.\n";

            $this->sendWhatsApp($phoneNumber, $message);

            return $message;
        } catch (\Exception $e)
        {
            Log::error('Error sending product catalog: '.$e->getMessage());

            // Fallback message
            $fallbackMessage = "📦 *Catálogo de Productos*\n\n";
            $fallbackMessage .= "Tenemos una amplia variedad de servicios:\n";
            $fallbackMessage .= "• Hosting y dominios\n";
            $fallbackMessage .= "• Desarrollo web y apps\n";
            $fallbackMessage .= "• Consultoría IT\n";
            $fallbackMessage .= "• Soporte técnico\n\n";
            $fallbackMessage .= '📞 Contacta a soporte: https://revisionalpha.com/contactenos';

            $this->sendWhatsApp($phoneNumber, $fallbackMessage);

            return $fallbackMessage;
        }
    }

    /**
     * Process DEMO command for automatic user registration
     */
    public function processDemoCommand($phoneNumber, $message)
    {
        try
        {
            $normalizedMessage = trim($message);

            // Check if message is exactly "DEMO" (case sensitive)
            if ($normalizedMessage === 'DEMO')
            {
                // Check if user already exists
                $existingUser = $this->getUserByPhone($phoneNumber);
                if ($existingUser && ! isset($existingUser->is_contact))
                {
                    $this->sendWhatsApp($phoneNumber, "¡Hola! Ya tienes una cuenta registrada en nuestro sistema. 😊\n\nPuedes acceder a tu área de cliente o contactarnos si necesitas ayuda.");

                    return ['success' => true, 'message' => 'User already exists'];
                }

                // Start demo registration process
                $this->sendWhatsApp($phoneNumber, "🎉 ¡Bienvenido al DEMO de Idoneo Technologies!\n\nPara crear tu cuenta demo, necesito algunos datos:\n\n👤 Por favor, envíame tu *nombre completo*:");

                // Store demo state in conversation metadata
                $this->storeDemoState($phoneNumber, 'awaiting_name');

                return ['success' => true, 'message' => 'Demo registration started'];
            }

            // Check if we're in a demo registration flow
            $demoState = $this->getDemoState($phoneNumber);
            if ($demoState)
            {
                return $this->handleDemoRegistrationStep($phoneNumber, $message, $demoState);
            }

            return null;
        } catch (\Exception $e)
        {
            Log::error('Error processing demo command: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Handle demo registration steps
     */
    private function handleDemoRegistrationStep($phoneNumber, $message, $state)
    {
        try
        {
            switch ($state)
            {
                case 'awaiting_name':
                    if (strlen(trim($message)) < 2)
                    {
                        $this->sendWhatsApp($phoneNumber, '❌ Por favor, ingresa un nombre válido (mínimo 2 caracteres):');

                        return ['success' => false, 'message' => 'Invalid name'];
                    }

                    // Store name and ask for email
                    $this->storeDemoData($phoneNumber, 'name', trim($message));
                    $this->storeDemoState($phoneNumber, 'awaiting_email');
                    $this->sendWhatsApp($phoneNumber, "✅ Perfecto, *{$message}*!\n\n📧 Ahora envíame tu *email*:");

                    return ['success' => true, 'message' => 'Name collected'];

                case 'awaiting_email':
                    $email = trim($message);

                    // Validate email format
                    if (! filter_var($email, FILTER_VALIDATE_EMAIL))
                    {
                        $this->sendWhatsApp($phoneNumber, '❌ Por favor, ingresa un email válido (ejemplo: tu@email.com):');

                        return ['success' => false, 'message' => 'Invalid email'];
                    }

                    // Check if email already exists
                    $existingUser = \App\Models\User::where('email', $email)->first();
                    if ($existingUser)
                    {
                        $this->sendWhatsApp($phoneNumber, "❌ Este email ya está registrado en nuestro sistema.\n\n📧 Por favor, usa otro email:");

                        return ['success' => false, 'message' => 'Email already exists'];
                    }

                    // Create the demo user and contact
                    $result = $this->createDemoUser($phoneNumber, $email);

                    // Clear demo state
                    $this->clearDemoState($phoneNumber);

                    return $result;

                default:
                    $this->clearDemoState($phoneNumber);

                    return null;
            }
        } catch (\Exception $e)
        {
            Log::error('Error handling demo registration step: '.$e->getMessage());
            $this->clearDemoState($phoneNumber);

            return null;
        }
    }

    /**
     * Create demo user and contact
     */
    private function createDemoUser($phoneNumber, $email)
    {
        try
        {
            $name = $this->getDemoData($phoneNumber, 'name');
            $cleanPhone = \App\Helpers\PhoneHelper::clean($phoneNumber, '54', true);

            // Create user
            $user = \App\Models\User::create([
                'name' => $name,
                'email' => $email,
                'phone' => $cleanPhone,
                'password' => \Illuminate\Support\Facades\Hash::make('Simplicity!'),
                'email_verified_at' => now(),
            ]);

            // Assign role
            $user->assignRole('client');

            // Associate with team 1
            $user->teams()->attach(1, ['role' => 'client']);

            NewUserWelcomeEmailNotifier::queue($user, Team::find(1));

            // Create contact
            $contact = \App\Models\Contact::create([
                'team_id' => 1,
                'user_id' => $user->id,
                'name' => $name,
                'email' => $email,
                'phone' => $cleanPhone,
                'whatsapp' => $cleanPhone,
                'status_id' => 1,  // Active
                'creator_id' => 1,  // System user
            ]);

            // Associate contact with Idoneo Technologies (ID: 2)
            $idoneoTech = \App\Models\Enterprise::find(2);
            if ($idoneoTech)
            {
                $contact->enterprises()->attach(2);
            }

            // Send success message
            $responseMessage = "🎉 ¡Felicidades! Tu cuenta demo ha sido creada exitosamente.\n\n";
            $responseMessage .= "📧 Email: {$email}\n";
            $responseMessage .= "🔐 Contraseña temporal: Simplicity!\n\n";
            $responseMessage .= "🚀 Ahora tienes acceso a nuestros servicios de Idoneo Technologies:\n";
            $responseMessage .= "• Desarrollo de Software con IA\n";
            $responseMessage .= "• Gestión de Infraestructura en la Nube\n";
            $responseMessage .= "• Desarrollo de Apps Móviles\n";
            $responseMessage .= "• Consultoría en Ciberseguridad\n\n";
            $responseMessage .= "🌐 Visita nuestro sitio web: https://revisionalpha.com\n";
            $responseMessage .= "🌐 Accede a tu área de cliente: https://revisionalpha.com/login\n\n";
            $responseMessage .= '¡Gracias por probar nuestro demo! 🚀';

            $this->sendWhatsApp($phoneNumber, $responseMessage);

            // Clear demo data
            $this->clearDemoData($phoneNumber);

            Log::info('Demo user created successfully', [
                'user_id' => $user->id,
                'contact_id' => $contact->id,
                'email' => $email,
                'phone' => $phoneNumber,
            ]);

            return ['success' => true, 'message' => 'Demo user created'];
        } catch (\Exception $e)
        {
            Log::error('Error creating demo user: '.$e->getMessage());
            $this->sendWhatsApp($phoneNumber, '❌ Hubo un error creando tu cuenta demo. Por favor, intenta más tarde o contacta soporte.');
            $this->clearDemoData($phoneNumber);

            return ['success' => false, 'message' => 'Error creating user'];
        }
    }

    /**
     * Store demo registration state
     */
    private function storeDemoState($phoneNumber, $state)
    {
        \Illuminate\Support\Facades\Cache::put("demo_state_{$phoneNumber}", $state, 600);  // 10 minutes
    }

    /**
     * Get demo registration state
     */
    private function getDemoState($phoneNumber)
    {
        return \Illuminate\Support\Facades\Cache::get("demo_state_{$phoneNumber}");
    }

    /**
     * Clear demo registration state
     */
    private function clearDemoState($phoneNumber)
    {
        \Illuminate\Support\Facades\Cache::forget("demo_state_{$phoneNumber}");
    }

    /**
     * Store demo data
     */
    private function storeDemoData($phoneNumber, $key, $value)
    {
        $data = \Illuminate\Support\Facades\Cache::get("demo_data_{$phoneNumber}", []);
        $data[$key] = $value;
        \Illuminate\Support\Facades\Cache::put("demo_data_{$phoneNumber}", $data, 600);  // 10 minutes
    }

    /**
     * Get demo data
     */
    private function getDemoData($phoneNumber, $key)
    {
        $data = \Illuminate\Support\Facades\Cache::get("demo_data_{$phoneNumber}", []);

        return $data[$key] ?? null;
    }

    /**
     * Clear demo data
     */
    private function clearDemoData($phoneNumber)
    {
        \Illuminate\Support\Facades\Cache::forget("demo_data_{$phoneNumber}");
    }

    /**
     * Process QR code generation command
     */
    public function processQrCommand($phoneNumber, $message)
    {
        // Check if user is requesting QR code
        $qrKeywords = ['qr', 'QR', 'codigo', 'código', 'qrcode', 'QRCODE'];

        if (! in_array(trim($message), $qrKeywords))
        {
            return false;
        }

        try
        {
            // Get user information
            $user = $this->getUserByPhone($phoneNumber);

            if (! $user)
            {
                // If no user found, send generic QR
                $this->sendGenericQr($phoneNumber);

                return true;
            }

            // Generate personalized QR with user data
            $this->sendPersonalizedQr($phoneNumber, $user);

            return true;
        } catch (\Exception $e)
        {
            Log::error('Error processing QR command: '.$e->getMessage());
            $this->sendWhatsApp($phoneNumber, '❌ Hubo un error generando tu código QR. Por favor, intenta más tarde.');

            return true;
        }
    }

    /**
     * Send generic QR code for unknown users
     */
    private function sendGenericQr($phoneNumber)
    {
        try
        {
            // Generate QR code image
            $qrImagePath = $this->generateQrCodeImage(
                'https://revisionalpha.com/contactenos?name=NOMBRE&email=EMAIL&phone=PHONE&message=FRASE_INSPIRE_LARAVEL',
                'generic_qr',
            );

            if ($qrImagePath)
            {
                // Send QR image via WhatsApp
                $this->sendWhatsAppWithMedia($phoneNumber, $qrImagePath, 'generic_qr');

                $message = "📱 *Código QR de Contacto*\n\n";
                $message .= "🔗 *Enlace directo:*\n";
                $message .= "https://revisionalpha.com/contactenos?name=NOMBRE&email=EMAIL&phone=PHONE&message=FRASE_INSPIRE_LARAVEL\n\n";
                $message .= "💡 *Tip:* Personaliza el enlace reemplazando:\n";
                $message .= "• NOMBRE: Tu nombre completo\n";
                $message .= "• EMAIL: Tu correo electrónico\n";
                $message .= "• PHONE: Tu número de teléfono\n";
                $message .= "• FRASE_INSPIRE_LARAVEL: Tu mensaje personalizado\n\n";
                $message .= "🎯 *¿Necesitas ayuda?* Responde con 'ayuda' para más información.";

                $this->sendWhatsApp($phoneNumber, $message);
            } else
            {
                // Fallback to text-only if image generation fails
                $this->sendGenericQrTextOnly($phoneNumber);
            }
        } catch (\Exception $e)
        {
            Log::error('Error generating generic QR: '.$e->getMessage());
            $this->sendGenericQrTextOnly($phoneNumber);
        }
    }

    /**
     * Send personalized QR code for known users
     */
    private function sendPersonalizedQr($phoneNumber, $user)
    {
        try
        {
            // Prepare user data
            $name = $user->name ?? 'Usuario';
            $email = $user->email ?? 'email@ejemplo.com';
            $phone = $user->phone ?? $phoneNumber;

            // Create personalized message
            $personalMessage = "¡Hola {$name}! Estamos aquí para ayudarte con tus necesidades tecnológicas.";

            // Generate personalized URL
            $personalizedUrl = 'https://revisionalpha.com/contactenos?'.http_build_query([
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'message' => $personalMessage,
            ]);

            // Generate QR code image
            $qrImagePath = $this->generateQrCodeImage($personalizedUrl, 'personalized_qr');

            if ($qrImagePath)
            {
                // Send QR image via WhatsApp
                $this->sendWhatsAppWithMedia($phoneNumber, $qrImagePath, 'personalized_qr');

                $message = "👤 *Código QR Personalizado*\n";
                $message .= "Generado especialmente para: *{$name}*\n\n";
                $message .= "📱 *Datos incluidos:*\n";
                $message .= "• Nombre: {$name}\n";
                $message .= "• Email: {$email}\n";
                $message .= "• Teléfono: {$phone}\n";
                $message .= "• Mensaje: {$personalMessage}\n\n";
                $message .= "🔗 *Enlace personalizado:*\n";
                $message .= $personalizedUrl."\n\n";
                $message .= "💡 *¿Qué puedes hacer?*\n";
                $message .= "• Compartir este QR con colegas\n";
                $message .= "• Usarlo en presentaciones\n";
                $message .= "• Agregarlo a tu firma de email\n\n";
                $message .= "🎯 *¿Necesitas modificar algo?* Responde con 'modificar' para cambiar los datos.";

                $this->sendWhatsApp($phoneNumber, $message);
            } else
            {
                // Fallback to text-only if image generation fails
                $this->sendPersonalizedQrTextOnly($phoneNumber, $user);
            }
        } catch (\Exception $e)
        {
            Log::error('Error generating personalized QR: '.$e->getMessage());
            $this->sendPersonalizedQrTextOnly($phoneNumber, $user);
        }
    }

    /**
     * Generate QR code image using chillerlan/php-qrcode
     */
    private function generateQrCodeImage($data, $filename)
    {
        try
        {
            // Create QR code instance with PNG output
            $qrcode = new \chillerlan\QRCode\QRCode(new QROptions([
                'outputType' => QROutputInterface::GDIMAGE_PNG,
            ]));

            // Generate QR code as data URI (PNG)
            $qrImageDataUri = $qrcode->render($data);

            // Extract binary PNG data from data URI
            $pngBase64 = str_replace('data:image/png;base64,', '', $qrImageDataUri);
            $pngBinary = base64_decode($pngBase64);

            // Create storage directory if it doesn't exist
            $storagePath = storage_path('app/public/qr-codes');
            if (! file_exists($storagePath))
            {
                mkdir($storagePath, 0755, true);
            }

            // Generate unique filename
            $uniqueFilename = $filename.'_'.time().'_'.uniqid().'.png';
            $fullPath = $storagePath.'/'.$uniqueFilename;

            // Save binary PNG to file
            file_put_contents($fullPath, $pngBinary);

            // Return the public URL path
            return 'storage/qr-codes/'.$uniqueFilename;
        } catch (\Exception $e)
        {
            Log::error('Error generating QR code image: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Send WhatsApp message with media attachment (public for gateway use).
     *
     * @param  string|null  $caption  Optional text (e.g. "[Mensaje de voz]") to send with the media
     */
    public function sendWhatsAppWithMedia($phoneNumber, $mediaPath, $type = 'media', $caption = null)
    {
        $sender = $this->getSender();
        if ($sender !== $this)
        {
            return $sender->sendMedia($phoneNumber, $mediaPath, $caption);
        }

        return $this->doSendWhatsAppWithMedia($phoneNumber, $mediaPath, $type, $caption);
    }

    /**
     * Send WhatsApp message with media attachment using Twilio API
     */
    private function doSendWhatsAppWithMedia($phoneNumber, $mediaPath, $type, $caption = null)
    {
        app(WhatsAppCustomerServiceWindow::class)->assertOpen((string) $phoneNumber);

        try
        {
            $fullMediaPath = public_path($mediaPath);

            if (! file_exists($fullMediaPath))
            {
                Log::error("Media file not found: {$fullMediaPath}");

                return false;
            }

            // Format phone number for WhatsApp
            $whatsappTo = 'whatsapp:'.$this->formatPhoneNumber($phoneNumber);
            $whatsappFrom = 'whatsapp:'.$this->config['whatsapp_from'];

            // Get file info
            $fileSize = filesize($fullMediaPath);
            $fileExtension = pathinfo($fullMediaPath, PATHINFO_EXTENSION);
            $mimeType = $this->getMimeType($fileExtension);

            // Check file size (Twilio limit: 16MB for media)
            if ($fileSize > 16 * 1024 * 1024)
            {
                Log::error("File too large for Twilio: {$fileSize} bytes");

                return false;
            }

            // Get the full public URL for the media
            $publicUrl = url($mediaPath);

            // Body text: use caption when provided (e.g. voice message); for QR types use the legacy text
            $isQrType = in_array($type, ['generic_qr', 'personalized_qr'], true);
            $bodyText = $caption ?? ($isQrType ? '🔄 ¡Tu código QR está listo! Escanéalo para acceder a revision alpha.' : '🎤 Mensaje de voz');
            $bodyText = WhatsAppOutboundText::sanitize($bodyText);

            // For local development, Twilio cannot fetch .test URLs; send text only (caption or fallback)
            if (strpos($publicUrl, 'localhost') !== false || strpos($publicUrl, '.test') !== false)
            {
                Log::info("Local environment detected, sending text instead of media: {$publicUrl}");
                $message = $this->client->messages->create(
                    $whatsappTo,
                    [
                        'from' => $whatsappFrom,
                        'body' => $bodyText,
                    ],
                );
            } else
            {
                // Production: send with media and optional caption
                $message = $this->client->messages->create(
                    $whatsappTo,
                    [
                        'from' => $whatsappFrom,
                        'body' => $bodyText,
                        'mediaUrl' => [$publicUrl],
                    ],
                );
            }

            if ($message->sid)
            {
                Log::info('WhatsApp media message sent successfully', [
                    'message_sid' => $message->sid,
                    'to' => $phoneNumber,
                    'media_path' => $mediaPath,
                    'type' => $type,
                    'status' => $message->status,
                ]);

                // Save to conversation history
                $this->saveMediaMessageToHistory($phoneNumber, $message, $mediaPath, $type);

                return true;
            } else
            {
                Log::error('Failed to send WhatsApp media message: No message SID returned');

                return false;
            }
        } catch (\Exception $e)
        {
            Log::error('Error sending WhatsApp media: '.$e->getMessage(), [
                'phone_number' => $phoneNumber,
                'media_path' => $mediaPath,
                'type' => $type,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Format phone number for WhatsApp
     */
    private function formatPhoneNumber($phoneNumber)
    {
        // Remove all non-numeric characters
        $cleanNumber = preg_replace('/[^0-9]/', '', $phoneNumber);

        // Ensure it starts with country code
        if (strlen($cleanNumber) === 9 && substr($cleanNumber, 0, 1) === '9')
        {
            // Argentine mobile number, add 54
            $cleanNumber = '54'.$cleanNumber;
        } elseif (strlen($cleanNumber) === 10 && substr($cleanNumber, 0, 2) === '15')
        {
            // Argentine mobile with 15 prefix, replace with 54 9
            $cleanNumber = '54'.substr($cleanNumber, 2);
        }

        return $cleanNumber;
    }

    /**
     * Get MIME type for file extension
     */
    private function getMimeType($extension)
    {
        $mimeTypes = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];

        return $mimeTypes[strtolower($extension)] ?? 'application/octet-stream';
    }

    /**
     * Save media message to conversation history
     */
    private function saveMediaMessageToHistory($phoneNumber, $twilioMessage, $mediaPath, $type)
    {
        try
        {
            $conversation = Conversation::create([
                'message_sid' => $twilioMessage->sid,
                'channel' => 'whatsapp',
                'from' => preg_replace('/[^0-9]/', '', $this->config['whatsapp_from']),
                'to' => preg_replace('/[^0-9]/', '', $phoneNumber),
                'body' => '🔄 ¡Tu código QR está listo! Escanéalo para acceder a revision alpha.',
                'status' => $twilioMessage->status ?? 'sent',
                'direction' => 'outbound',
                'team_id' => $this->team ? $this->team->id : null,
                'media' => [
                    [
                        'url' => url($mediaPath),
                        'content_type' => 'image/png',
                        'type' => $type,
                        'local_path' => $mediaPath,
                    ],
                ],
                'metadata' => [
                    'twilio_message_sid' => $twilioMessage->sid,
                    'qr_type' => $type,
                    'media_sent' => true,
                    'file_path' => $mediaPath,
                ],
            ]);

            Log::info('Media message saved to conversation history', [
                'conversation_id' => $conversation->id,
                'message_sid' => $twilioMessage->sid,
                'phone_number' => $phoneNumber,
            ]);
        } catch (\Exception $e)
        {
            Log::error('Error saving media message to history: '.$e->getMessage());
        }
    }

    /**
     * Fallback methods for text-only responses
     */
    private function sendGenericQrTextOnly($phoneNumber)
    {
        $message = "🔄 Generando tu código QR...\n\n";
        $message .= "📱 *Código QR de Contacto*\n";
        $message .= "Este QR te llevará a nuestra página de contacto.\n\n";
        $message .= "🔗 *Enlace directo:*\n";
        $message .= "https://revisionalpha.com/contactenos?name=NOMBRE&email=EMAIL&phone=PHONE&message=FRASE_INSPIRE_LARAVEL\n\n";
        $message .= "💡 *Tip:* Personaliza el enlace reemplazando:\n";
        $message .= "• NOMBRE: Tu nombre completo\n";
        $message .= "• EMAIL: Tu correo electrónico\n";
        $message .= "• PHONE: Tu número de teléfono\n";
        $message .= "• FRASE_INSPIRE_LARAVEL: Tu mensaje personalizado\n\n";
        $message .= "🎯 *¿Necesitas ayuda?* Responde con 'ayuda' para más información.";

        $this->sendWhatsApp($phoneNumber, $message);
    }

    private function sendPersonalizedQrTextOnly($phoneNumber, $user)
    {
        $name = $user->name ?? 'Usuario';
        $email = $user->email ?? 'email@ejemplo.com';
        $phone = $user->phone ?? $phoneNumber;

        $personalMessage = "¡Hola {$name}! Estamos aquí para ayudarte con tus necesidades tecnológicas.";

        $personalizedUrl = 'https://revisionalpha.com/contactenos?'.http_build_query([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'message' => $personalMessage,
        ]);

        $message = "🔄 Generando tu código QR personalizado...\n\n";
        $message .= "👤 *Código QR Personalizado*\n";
        $message .= "Generado especialmente para: *{$name}*\n\n";
        $message .= "📱 *Datos incluidos:*\n";
        $message .= "• Nombre: {$name}\n";
        $message .= "• Email: {$email}\n";
        $message .= "• Teléfono: {$phone}\n";
        $message .= "• Mensaje: {$personalMessage}\n\n";
        $message .= "🔗 *Enlace personalizado:*\n";
        $message .= $personalizedUrl."\n\n";
        $message .= "💡 *¿Qué puedes hacer?*\n";
        $message .= "• Compartir este QR con colegas\n";
        $message .= "• Usarlo en presentaciones\n";
        $message .= "• Agregarlo a tu firma de email\n\n";
        $message .= "🎯 *¿Necesitas modificar algo?* Responde con 'modificar' para cambiar los datos.";

        $this->sendWhatsApp($phoneNumber, $message);
    }

    /**
     * Send WhatsApp message with interactive quick reply buttons
     */
    private function sendWhatsAppWithButtons($phoneNumber, $message, $buttons)
    {
        try
        {
            $formattedTo = 'whatsapp:'.$phoneNumber;
            $statusCallbackUrl = url(route('whatsapp.status'));

            // Format buttons for Twilio WhatsApp Interactive Messages
            $interactiveData = [
                'type' => 'button',
                'body' => [
                    'text' => $message,
                ],
                'action' => [
                    'buttons' => array_map(function ($button)
                    {
                        return [
                            'type' => 'reply',
                            'reply' => [
                                'id' => $button['reply']['id'],
                                'title' => substr($button['reply']['title'], 0, 20),  // WhatsApp limit: 20 chars
                            ],
                        ];
                    }, $buttons),
                ],
            ];

            // Try to send interactive message (requires Twilio configuration)
            try
            {
                $twilioMessage = $this->client->messages->create(
                    $formattedTo,
                    [
                        'from' => 'whatsapp:'.$this->config['whatsapp_from'],
                        'statusCallback' => $statusCallbackUrl,
                        'body' => json_encode($interactiveData),  // Send as JSON for now
                    ],
                );
            } catch (\Exception $interactiveError)
            {
                // Fallback: Send as regular message with numbered options
                Log::warning('Interactive buttons not supported, using text fallback');

                $fallbackMessage = $message."\n\n";
                foreach ($buttons as $index => $button)
                {
                    $fallbackMessage .= ($index + 1).'. '.$button['reply']['title']."\n";
                }
                $fallbackMessage .= "\nResponde con el número de tu opción.";

                $twilioMessage = $this->client->messages->create(
                    $formattedTo,
                    [
                        'from' => 'whatsapp:'.$this->config['whatsapp_from'],
                        'statusCallback' => $statusCallbackUrl,
                        'body' => $fallbackMessage,
                    ],
                );
            }

            // Save outbound message to database
            Conversation::create([
                'message_sid' => $twilioMessage->sid,
                'from_number' => $this->formatPhoneNumber($this->config['whatsapp_from']),
                'to_number' => $this->formatPhoneNumber($phoneNumber),
                'direction' => 'outbound',
                'status' => $twilioMessage->status,
                'body' => $message,
                'channel' => 'whatsapp',
                'metadata' => json_encode(['buttons' => $buttons]),
            ]);

            Log::info('WhatsApp message with buttons sent', [
                'to' => $phoneNumber,
                'sid' => $twilioMessage->sid,
                'buttons_count' => count($buttons),
            ]);

            return $twilioMessage;
        } catch (\Exception $e)
        {
            Log::error('Error sending WhatsApp with buttons: '.$e->getMessage());

            // Fallback to regular message
            return $this->sendWhatsApp($phoneNumber, $message);
        }
    }

    /**
     * Process cart-related commands from WhatsApp messages
     */
    public function processCartCommands($phoneNumber, $message)
    {
        try
        {
            // DEBUG: Log phone number and message for troubleshooting
            Log::info('Cart command received', [
                'phone_number' => $phoneNumber,
                'message' => $message,
                'phone_length' => strlen($phoneNumber),
                'phone_format' => 'Raw from WhatsApp',
            ]);

            $normalizedMessage = $this->normalizeWhatsAppCommandText($message);
            $teamId = $this->resolveCartTeamId($phoneNumber);

            $cartSessionKey = WhatsAppCartSessionKey::fromPhone($phoneNumber);
            if ($cartSessionKey === '')
            {
                return null;
            }

            $existingCart = $this->shoppingCarts()->findWhatsApp($teamId, (string) $phoneNumber);
            $currentCartItems = $this->shoppingCarts()->linesOrEmpty($existingCart);
            Log::info('Cart session set', [
                'phone_number' => $phoneNumber,
                'cart_session_key' => $cartSessionKey,
                'cart_items_count' => $currentCartItems->count(),
                'cart_total' => $existingCart ? $this->shoppingCarts()->total($existingCart) : 0,
                'team_id' => $teamId,
            ]);

            $affirmativeCheckout = ['si', 'sí', 'yes', 'confirmar', 'aceptar', 'proceder'];
            $negativeCheckout = ['no', 'nah', 'seguir comprando', 'continuar', 'agregar mas', 'cancelar'];

            // Only treat SÍ/NO as checkout answers after we sent "¿Quieres confirmar tu compra?"
            if (in_array($normalizedMessage, $affirmativeCheckout, true))
            {
                if ($this->hasCheckoutPending($phoneNumber))
                {
                    $this->forgetCheckoutPending($phoneNumber);

                    return $this->confirmCheckout($phoneNumber, $teamId);
                }

                return null;
            }

            if (in_array($normalizedMessage, $negativeCheckout, true))
            {
                if ($this->hasCheckoutPending($phoneNumber))
                {
                    $this->forgetCheckoutPending($phoneNumber);

                    return $this->continueShoppingFromCheckout($phoneNumber);
                }

                return null;
            }

            // Remove from cart: quitar todo X | quitar N X | quitar X
            if (preg_match('/^(quitar|eliminar|sacar|borrar)\s+(todo|todos)\s+(.+)$/iu', $normalizedMessage, $removeAllMatch))
            {
                $needle = $this->sanitizeRemoveProductNeedle($removeAllMatch[3]);
                if ($needle !== '')
                {
                    return $this->removeFromCart($phoneNumber, $needle, $teamId, null);
                }
            }

            if (preg_match('/^(quitar|eliminar|sacar|restar|borrar)\s+(?:(\d+)\s+)?(.+)$/iu', $normalizedMessage, $removeMatch))
            {
                $rest = trim($removeMatch[3]);
                if (! preg_match('/^(todo|todos)\s+/iu', $rest))
                {
                    $qty = isset($removeMatch[2]) && $removeMatch[2] !== '' ? max(1, (int) $removeMatch[2]) : 1;
                    $needle = $this->sanitizeRemoveProductNeedle($rest);
                    if ($needle !== '')
                    {
                        return $this->removeFromCart($phoneNumber, $needle, $teamId, $qty);
                    }
                }
            }

            $addCommand = WhatsAppNaturalCartPhrase::addToCartCommand($normalizedMessage);
            if ($addCommand !== null)
            {
                return $this->addToCartFromNeedle($phoneNumber, $teamId, $addCommand['needle'], $addCommand['quantity']);
            }

            if (WhatsAppNaturalCartPhrase::isViewCart($normalizedMessage))
            {
                return $this->viewCart($phoneNumber, $teamId);
            }

            // Check for clear cart commands
            if (in_array($normalizedMessage, ['vaciar carrito', 'limpiar carrito', 'borrar carrito', 'clear cart'], true))
            {
                $this->forgetCheckoutPending($phoneNumber);

                return $this->clearCart($phoneNumber, $teamId);
            }

            // Check for checkout commands ("checkout" English kept for compatibility; user-facing copy uses "finalizar")
            $checkoutTriggers = [
                'checkout',
                'finalizar',
                'finalizar compra',
                'pagar',
                'comprar todo',
                'cerrar pedido',
                'cerrar el pedido',
                'terminar compra',
                'confirmar pedido',
            ];
            if (in_array($normalizedMessage, $checkoutTriggers, true))
            {
                return $this->initiateCheckout($phoneNumber, $teamId);
            }

            return null;
        } catch (\Throwable $e)
        {
            Log::error('Error processing cart commands: '.$e->getMessage());

            return null;
        }
    }

    private function sanitizeRemoveProductNeedle(string $raw): string
    {
        $t = trim($raw);
        $t = preg_replace('/\s+del\s+carrito\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/^\s*(?:el|la|los|las)\s+/iu', '', $t) ?? $t;

        return trim($t);
    }

    private function sanitizeAgregarProductName(string $raw): string
    {
        $t = trim($raw);
        $t = preg_replace('/\s+iguales?\s+al\s+carrito\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+al\s+carrito\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+iguales?\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/^\s*(?:el|la|los|las)\s+/iu', '', $t) ?? $t;

        return trim($t);
    }

    /**
     * Detect the most likely inbound intent to route the message into a specific flow.
     *
     * @return 'assistant'|'cart'|'product'|'service'|'demo'|'qr'
     */
    private function detectWhatsAppIntent(string $message): string
    {
        $normalized = mb_strtolower(trim(\Illuminate\Support\Str::ascii($message)));

        if ($normalized === '')
        {
            return 'assistant';
        }

        $demoPattern = '/^(demo|crear demo|cuenta demo)\b/u';
        if (preg_match($demoPattern, $normalized) === 1)
        {
            return 'demo';
        }

        $qrPattern = '/\b(qr|codigo qr|codigo de qr|codigo)\b/u';
        if (preg_match($qrPattern, $normalized) === 1)
        {
            return 'qr';
        }

        $servicePattern = '/\b(servicio|servicios|soporte|asistencia|tecnico|tecnica)\b/u';
        if (preg_match($servicePattern, $normalized) === 1)
        {
            return 'service';
        }

        if (WhatsAppNaturalCartPhrase::isViewCart($normalized))
        {
            return 'cart';
        }

        $cartExact = [
            'vaciar carrito',
            'limpiar carrito',
            'borrar carrito',
            'clear cart',
            'checkout',
            'finalizar',
            'finalizar compra',
            'pagar',
            'comprar todo',
            'cerrar pedido',
            'cerrar el pedido',
            'terminar compra',
            'confirmar pedido',
            'si',
            'sí',
            'yes',
            'no',
            'nah',
            'seguir comprando',
            'continuar',
            'agregar mas',
            'cancelar',
        ];
        if (in_array($normalized, $cartExact, true))
        {
            return 'cart';
        }

        if (preg_match('/^(quitar|eliminar|sacar|restar|borrar)\s+/u', $normalized) === 1)
        {
            return 'cart';
        }

        if (WhatsAppNaturalCartPhrase::addToCartCommand($normalized) !== null)
        {
            return 'cart';
        }

        $productPattern = '/\b(producto|productos|catalogo|pedido|pedidos)\b/u';
        if (preg_match($productPattern, $normalized) === 1)
        {
            return 'product';
        }

        return 'assistant';
    }

    /**
     * @return list<string>
     */
    private function productSearchNeedleVariants(string $needle): array
    {
        $needle = trim($needle);
        if ($needle === '')
        {
            return [];
        }

        $variants = [$needle];
        if (mb_strlen($needle) >= 5 && preg_match('/[^s]s$/iu', $needle))
        {
            $variants[] = mb_substr($needle, 0, -1);
        }

        return array_values(array_unique(array_filter($variants)));
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function addToCartFromNeedle(string $phoneNumber, int $teamId, string $needle, int $quantity): array
    {
        $needle = trim($needle);
        if ($needle === '')
        {
            $lastProductId = WhatsAppLastOfferedProduct::id($phoneNumber, $teamId);
            if ($lastProductId !== null)
            {
                $lastProduct = Product::withoutGlobalScope('team')
                    ->where('team_id', $teamId)
                    ->where('id', $lastProductId)
                    ->first();
                if ($lastProduct)
                {
                    return $this->addToCart($phoneNumber, $lastProduct->name, $teamId, $quantity);
                }
            }

            $this->sendWhatsApp(
                $phoneNumber,
                'Decime qué producto y te lo sumo. Por ejemplo el nombre o el código.',
            );

            return ['success' => false, 'message' => 'No last offered product'];
        }

        return $this->addToCart($phoneNumber, $needle, $teamId, $quantity);
    }

    private function productForCartNeedle(int $teamId, string $needle): ?\App\Models\Product
    {
        $found = WhatsAppCartProductFinder::find($teamId, $needle);
        if ($found)
        {
            return $found;
        }

        $variants = $this->productSearchNeedleVariants($needle);
        foreach ($variants as $v)
        {
            $found = WhatsAppCartProductFinder::find($teamId, $v);
            if ($found)
            {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function findCartItemsMatchingNeedle(ShoppingCart $cart, int $teamId, string $needle): \Illuminate\Support\Collection
    {
        $needle = trim($needle);
        if ($needle === '')
        {
            return collect();
        }

        $product = $this->productForCartNeedle($teamId, $needle);
        $lines = $this->shoppingCarts()->lines($cart);

        if ($product)
        {
            $item = $lines->first(function ($row) use ($product)
            {
                return (int) $row->id === (int) $product->id;
            });
            if ($item)
            {
                return collect([$item]);
            }
        }

        $matches = collect();
        foreach ($lines as $item)
        {
            if (mb_stripos((string) $item->name, $needle) !== false)
            {
                $matches->push($item);
            }
        }

        return $matches->unique('id')->values();
    }

    /**
     * @param  ?int  $removeQuantity  null = remove the line entirely; positive = subtract units
     */
    private function removeFromCart(string $phoneNumber, string $productNeedle, int $teamId, ?int $removeQuantity): array
    {
        try
        {
            $cart = $this->shoppingCarts()->forWhatsApp($teamId, (string) $phoneNumber);
            $items = $this->findCartItemsMatchingNeedle($cart, $teamId, $productNeedle);

            if ($items->isEmpty())
            {
                $response = "❌ **No encontré *{$productNeedle}* en tu carrito.**\n\n";
                $response .= "📋 Escribí *carrito* para ver lo que tenés o *productos* para el catálogo.\n";
                $response .= '💡 *Quitar* cantidad y nombre, o *quitar todo* el nombre — sacás unidades o el ítem entero';

                $this->sendWhatsApp($phoneNumber, $response);

                return ['success' => false, 'message' => 'Cart item not found'];
            }

            if ($items->count() > 1)
            {
                $names = $items->pluck('name')->unique()->implode(', ');
                $response = "🔎 **Varios productos coinciden:** {$names}\n\n";
                $response .= 'Escribí el nombre o código más completo, o *carrito* para ver el detalle.';

                $this->sendWhatsApp($phoneNumber, $response);

                return ['success' => false, 'message' => 'Ambiguous cart match'];
            }

            $item = $items->first();
            $itemId = $item->id;
            $currentQty = (int) $item->quantity;
            $removeAll = $removeQuantity === null;
            $toRemove = $removeAll ? $currentQty : min($removeQuantity, $currentQty);

            if ($toRemove <= 0)
            {
                $response = '❌ Cantidad inválida. Probá de nuevo, por ejemplo *quitar 2 yerba* o *quitar todo pan*.';

                $this->sendWhatsApp($phoneNumber, $response);

                return ['success' => false, 'message' => 'Invalid quantity'];
            }

            $newQty = $currentQty - $toRemove;
            $this->shoppingCarts()->setProductQuantity($cart, (int) $itemId, $newQty);

            $this->forgetCheckoutPending($phoneNumber);

            $currency = '$';
            $product = \App\Models\Product::withoutGlobalScope('team')->where('team_id', $teamId)->where('id', $itemId)->first();
            if ($product && $product->currency)
            {
                $currency = $product->currency->symbol;
            }

            $removedPhrase = $removeAll || $newQty <= 0
                ? 'Sacamos *'.$item->name.'* del carrito.'
                : "Quitamos *{$toRemove}* de *{$item->name}* (quedan *{$newQty}*).";

            $response = "✅ {$removedPhrase}\n\n";
            if (ShopCustomerPrices::cartShows((int) $teamId, $this->shoppingCarts()->linesOrEmpty($cart)))
            {
                $response .= '🛒 **Total del carrito**: '.$currency.number_format($this->shoppingCarts()->total($cart), 2)."\n";
            }
            $response .= '📦 **Ítems**: '.$this->shoppingCarts()->quantity($cart)."\n\n";
            $response .= "**Opciones:**\n";
            $response .= "• Escribí *carrito* para ver todos tus productos\n";
            $response .= "• *Comprar* más el producto, o *agregar* cantidad y producto para sumar más\n";
            $response .= "• *Quitar* cantidad y producto o *quitar todo* el producto — sacar del carrito\n";
            $response .= '• *Finalizar* — cerrar el pedido (luego te pediré *SÍ*)';

            $this->sendWhatsApp($phoneNumber, $response);

            Log::info('Cart item removed or reduced', [
                'phone' => $phoneNumber,
                'item_id' => $itemId,
                'removed' => $toRemove,
                'new_qty' => max(0, $newQty),
            ]);

            return ['success' => true, 'message' => 'Cart updated'];
        } catch (\Exception $e)
        {
            Log::error('Error removing from cart: '.$e->getMessage());
            $this->sendWhatsApp($phoneNumber, '❌ No pudimos actualizar el carrito. Probá de nuevo.');

            return ['success' => false, 'message' => 'Error removing from cart'];
        }
    }

    /**
     * Add product to cart
     */
    private function addToCart($phoneNumber, $productName, $teamId, int $addQuantity = 1)
    {
        try
        {
            $needle = trim($productName);
            $addQuantity = max(1, min(500, $addQuantity));
            $product = $this->productForCartNeedle($teamId, $needle);

            if (! $product && preg_match('/^\d+$/', $needle) === 1 && (int) $needle <= 500)
            {
                return $this->addToCartFromNeedle((string) $phoneNumber, (int) $teamId, '', (int) $needle);
            }

            if (! $product)
            {
                $response = "No encontré *{$needle}*. Probá con el nombre o el código del producto.";

                $this->sendWhatsApp($phoneNumber, $response);

                return ['success' => false, 'message' => 'Product not found'];
            }

            $cart = $this->shoppingCarts()->forWhatsApp((int) $teamId, (string) $phoneNumber);
            $line = $this->shoppingCarts()->addProduct($cart, $product, $addQuantity);
            $quantity = (int) $line->quantity;

            $currency = $product->currency ? $product->currency->symbol : '$';

            $addedPhrase = $addQuantity > 1
                ? "Se agregaron *{$addQuantity}* unidades de **{$product->name}**"
                : "**{$product->name}** agregado al carrito";

            $response = "✅ {$addedPhrase}\n\n";
            if (ShopCustomerPrices::productShows($product))
            {
                $response .= "💰 **Precio unitario**: {$currency}".number_format($product->currentSellingPrice(), 2)."\n";
            }
            $response .= "📦 **Cantidad en carrito**: {$quantity}\n";
            $response .= '🏷️ **Categoría**: '.($product->category?->name ?? 'General')."\n\n";
            if (ShopCustomerPrices::productShows($product))
            {
                $response .= "🛒 **Total del carrito**: {$currency}".number_format($this->shoppingCarts()->total($cart), 2)."\n\n";
            } else
            {
                $response .= "\n";
            }
            $response .= "**Opciones:**\n";
            $response .= "• Escribí *carrito* para ver todos tus productos\n";
            $response .= "• *Comprar* más el producto, o *agregar* la cantidad y el producto para sumar más\n";
            $response .= "• *Quitar* cantidad y producto o *quitar todo* el producto — sacar del carrito\n";
            $response .= '• *Finalizar* — cerrar el pedido (luego te pediré *SÍ*)';

            $this->sendWhatsApp($phoneNumber, $response);

            WhatsAppLastOfferedProduct::remember((string) $phoneNumber, $teamId, (int) $product->id);

            Log::info('Product added to cart', [
                'phone' => $phoneNumber,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => $quantity,
                'added' => $addQuantity,
                'cart_total' => $this->shoppingCarts()->total($cart),
            ]);

            return ['success' => true, 'message' => 'Product added to cart'];
        } catch (\Throwable $e)
        {
            Log::error('Error adding to cart: '.$e->getMessage(), [
                'exception' => $e::class,
            ]);
            $this->sendWhatsApp($phoneNumber, 'No pude sumarlo ahora. Probá de nuevo con el nombre o el código.');

            return ['success' => false, 'message' => 'Error adding to cart'];
        }
    }

    /**
     * View cart contents
     */
    private function viewCart($phoneNumber, $teamId)
    {
        try
        {
            $response = WhatsAppCartPresenter::customerMessage((int) $teamId, (string) $phoneNumber);

            $this->sendWhatsApp($phoneNumber, $response);

            Log::info('Cart viewed', [
                'phone' => $phoneNumber,
                'team_id' => $teamId,
            ]);

            return ['success' => true, 'message' => $response];
        } catch (\Exception $e)
        {
            Log::error('Error viewing cart: '.$e->getMessage());
            $this->sendWhatsApp($phoneNumber, '❌ Error al mostrar carrito. Inténtalo nuevamente.');

            return ['success' => false, 'message' => 'Error viewing cart'];
        }
    }

    /**
     * Clear cart
     */
    private function clearCart($phoneNumber, $teamId)
    {
        try
        {
            $cart = $this->shoppingCarts()->findWhatsApp((int) $teamId, (string) $phoneNumber);
            if ($cart)
            {
                $this->shoppingCarts()->clear($cart);
            }

            $response = "🗑️ **Carrito vaciado exitosamente**\n\n";
            $response .= "📋 Escribe 'productos' para ver nuestro catálogo\n";
            $response .= '💡 Usá *comprar* más el nombre del producto para sumar ítems';

            $this->sendWhatsApp($phoneNumber, $response);

            Log::info('Cart cleared', ['phone' => $phoneNumber]);

            return ['success' => true, 'message' => 'Cart cleared'];
        } catch (\Exception $e)
        {
            Log::error('Error clearing cart: '.$e->getMessage());
            $this->sendWhatsApp($phoneNumber, '❌ Error al vaciar carrito. Inténtalo nuevamente.');

            return ['success' => false, 'message' => 'Error clearing cart'];
        }
    }

    /**
     * Initiate checkout process with confirmation
     */
    private function initiateCheckout($phoneNumber, $teamId)
    {
        try
        {
            $cart = $this->shoppingCarts()->findWhatsApp((int) $teamId, (string) $phoneNumber);
            $cartItems = $this->shoppingCarts()->linesOrEmpty($cart);

            if ($cartItems->isEmpty())
            {
                $this->forgetCheckoutPending($phoneNumber);
                $response = "❌ **Tu carrito está vacío**\n\n";
                $response .= '📋 *comprar* más un producto | *productos* para el catálogo';

                $this->sendWhatsApp($phoneNumber, $response);

                return ['success' => false, 'message' => $response];
            }

            $total = $this->shoppingCarts()->total($cart);
            $showPrices = ShopCustomerPrices::cartShows((int) $teamId, $cartItems);

            $response = "🛒 **Resumen de tu compra**\n\n";

            foreach ($cartItems as $item)
            {
                $response .= $showPrices
                    ? "• {$item->name} x{$item->quantity} - \$".number_format($item->price * $item->quantity, 2)."\n"
                    : "• {$item->name} x{$item->quantity}\n";
            }

            $response .= $showPrices
                ? "\n💰 **TOTAL: \$".number_format($total, 2)."**\n"
                : "\n";
            $response .= '📦 **Items**: '.$this->shoppingCarts()->quantity($cart)."\n\n";

            $checkoutStore = $this->resolveStoreForWhatsAppCart($teamId, $cartItems);
            $response .= $this->formatStoreCheckoutOptionsForWhatsApp($checkoutStore);

            $response .= "❓ **¿Confirmamos el pedido?**\n\n";
            $response .= "Responde *SÍ* solo ahora para confirmar este pedido, o *NO* para seguir agregando productos.\n";
            $response .= '(Si no ves este mensaje como último paso, escribe *carrito* o *finalizar* de nuevo.)';

            $this->sendWhatsApp($phoneNumber, $response);
            $this->rememberCheckoutPending($phoneNumber);

            // Log checkout initiation
            Log::info('Checkout initiated - awaiting confirmation', [
                'phone' => $phoneNumber,
                'items_count' => $cartItems->count(),
                'total' => $total,
                'items' => $cartItems->map(fn (object $item): array => (array) $item)->all(),
            ]);

            return ['success' => true, 'message' => $response];
        } catch (\Exception $e)
        {
            Log::error('Error initiating checkout: '.$e->getMessage());
            $this->forgetCheckoutPending($phoneNumber);
            $this->sendWhatsApp($phoneNumber, '❌ Error al finalizar la compra. Contactá soporte.');

            return ['success' => false, 'message' => 'Error in checkout'];
        }
    }

    /**
     * Confirm checkout and process final purchase
     */
    private function confirmCheckout($phoneNumber, $teamId)
    {
        try
        {
            $cart = $this->shoppingCarts()->findWhatsApp((int) $teamId, (string) $phoneNumber);
            $cartItems = $this->shoppingCarts()->linesOrEmpty($cart);

            if ($cartItems->isEmpty())
            {
                $this->forgetCheckoutPending($phoneNumber);
                $response = "❌ **Tu carrito está vacío**\n\n";
                $response .= '📋 Escribí *productos* o preguntá por un producto; para sumar: *comprar* más el nombre o código del producto.';

                $this->sendWhatsApp($phoneNumber, $response);

                return ['success' => false, 'message' => $response];
            }

            $total = $this->shoppingCarts()->total($cart);
            $cleanDigits = preg_replace('/[^0-9]/', '', (string) $phoneNumber);

            $checkoutStore = $this->resolveStoreForWhatsAppCart($teamId, $cartItems);
            $checkoutSnapshot = $this->buildCheckoutSnapshotForOrder($checkoutStore);

            try
            {
                $order = app(WhatsAppCheckoutOrderService::class)->createFromWhatsAppCart(
                    $teamId,
                    $cleanDigits,
                    $cartItems,
                    (float) $total,
                    $checkoutStore?->id,
                    $checkoutSnapshot,
                );
            } catch (\Throwable $e)
            {
                Log::error('WhatsApp checkout order create failed: '.$e->getMessage(), [
                    'exception' => $e,
                    'team_id' => $teamId,
                    'phone' => $cleanDigits,
                ]);
                $this->forgetCheckoutPending($phoneNumber);
                $this->sendWhatsApp($phoneNumber, '❌ No pudimos registrar tu pedido. Probá *finalizar* de nuevo o escribinos.');

                return ['success' => false, 'message' => 'Order create failed'];
            }

            $showPrices = ShopCustomerPrices::storeShows($checkoutStore);

            $response = "✅ **¡Compra confirmada!**\n\n";
            $response .= "📋 **Resumen del pedido:**\n";

            foreach ($cartItems as $item)
            {
                $response .= $showPrices
                    ? "• {$item->name} x{$item->quantity} - \$".number_format($item->price * $item->quantity, 2)."\n"
                    : "• {$item->name} x{$item->quantity}\n";
            }

            $response .= $showPrices
                ? "\n💰 **TOTAL: \$".number_format($total, 2)."**\n"
                : "\n";
            $response .= '📦 **Items**: '.$this->shoppingCarts()->quantity($cart)."\n\n";

            $response .= "🧾 **Tu pedido quedó registrado**\n";
            $response .= '• **Nº de orden:** #'.$order->order_number."\n";
            if ($checkoutStore)
            {
                $response .= '• **Sucursal:** '.$checkoutStore->name."\n";
            }
            $response .= "• Guardá ese número por si necesitás seguimiento por acá.\n\n";

            $response .= "📞 **¿Dudas?**\n";
            $response .= "• Respondé en este chat\n";
            $response .= "• Web: https://revisionalpha.com/contactenos\n\n";

            $response .= '¡Gracias por tu compra! 🎉';

            $this->sendWhatsApp($phoneNumber, $response);

            Log::info('Checkout confirmed and order created', [
                'phone' => $phoneNumber,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'items_count' => $cartItems->count(),
                'total' => $total,
            ]);

            $this->shoppingCarts()->clear($cart);
            $this->forgetCheckoutPending($phoneNumber);

            return ['success' => true, 'message' => $response];
        } catch (\Exception $e)
        {
            Log::error('Error confirming checkout: '.$e->getMessage());
            $this->forgetCheckoutPending($phoneNumber);
            $this->sendWhatsApp($phoneNumber, '❌ Error al confirmar compra. Por favor inténtalo nuevamente.');

            return ['success' => false, 'message' => 'Error confirming checkout'];
        }
    }

    /**
     * Continue shopping from checkout
     */
    private function continueShoppingFromCheckout($phoneNumber)
    {
        try
        {
            $response = "🛍️ **Seguimos con tu compra**\n\n";
            $response .= "Tu carrito sigue igual. Podés sumar más productos o revisar el total.\n\n";
            $response .= "📋 **Pasos:**\n";
            $response .= "• *Comprar* el nombre o código, o *agregar* cantidad y nombre — agregar al carrito\n";
            $response .= "• *carrito* — ver ítems y subtotales\n";
            $response .= "• *Quitar* cantidad y producto o *quitar todo* el nombre — sacar del carrito\n";
            $response .= "• *finalizar* — pedir confirmación del pedido\n";
            $response .= "• *productos* — catálogo completo\n\n";
            $response .= '💡 Decime qué producto querés y te ayudo a agregarlo.';

            $this->sendWhatsApp($phoneNumber, $response);

            Log::info('User chose to continue shopping', [
                'phone' => $phoneNumber,
                'cart_items_count' => $this->shoppingCarts()->whatsAppLines($this->resolveCartTeamId((string) $phoneNumber), (string) $phoneNumber)->count(),
            ]);

            return ['success' => true, 'message' => $response];
        } catch (\Exception $e)
        {
            Log::error('Error processing continue shopping: '.$e->getMessage());
            $this->sendWhatsApp($phoneNumber, '❌ Error al procesar solicitud. Inténtalo nuevamente.');

            return ['success' => false, 'message' => 'Error processing continue shopping'];
        }
    }

    /**
     * Branch used for checkout copy and {@see Order::store_id} (single store or main when ambiguous / empty).
     *
     * @param  \Illuminate\Support\Collection<int, object>  $cartItems
     */
    private function resolveStoreForWhatsAppCart(int $teamId, $cartItems): ?Store
    {
        $storeIds = [];
        foreach ($cartItems as $item)
        {
            $attrs = $this->normalizeCartItemAttributesForCheckout($item->attributes ?? null);
            $sid = isset($attrs['store_id']) && $attrs['store_id'] !== null && $attrs['store_id'] !== ''
                ? (int) $attrs['store_id']
                : null;
            if ($sid <= 0 && (int) $item->id > 0)
            {
                $pid = (int) $item->id;
                $sid = (int) (Product::withoutGlobalScope('team')
                    ->where('team_id', $teamId)
                    ->where('id', $pid)
                    ->value('store_id') ?? 0);
            }
            if ($sid > 0)
            {
                $storeIds[] = $sid;
            }
        }
        $storeIds = array_values(array_unique($storeIds));

        if ($storeIds === [])
        {
            return Store::ensureMainStoreForTeam($teamId);
        }

        if (count($storeIds) === 1)
        {
            $store = Store::withoutGlobalScope('team')
                ->where('team_id', $teamId)
                ->where('id', $storeIds[0])
                ->first();

            return $store ?? Store::ensureMainStoreForTeam($teamId);
        }

        return Store::ensureMainStoreForTeam($teamId);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeCartItemAttributesForCheckout(mixed $attributes): array
    {
        if ($attributes === null)
        {
            return [];
        }
        if (is_array($attributes))
        {
            return $attributes;
        }
        if (is_object($attributes))
        {
            $decoded = json_decode(json_encode($attributes), true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function formatStoreCheckoutOptionsForWhatsApp(?Store $store): string
    {
        if (! $store)
        {
            return '';
        }
        $block = "\n🏪 **{$store->name}**\n";
        $block .= '**'.__('Medios de pago aceptados').":**\n";
        foreach ($store->enabledCheckoutPaymentMethods() as $key)
        {
            $labels = Store::checkoutPaymentMethodLabels();
            $block .= '• '.($labels[$key] ?? $key)."\n";
        }
        $block .= '**'.__('Formas de entrega').":**\n";
        foreach ($store->enabledCheckoutFulfillmentTypes() as $key)
        {
            $labels = Store::checkoutFulfillmentLabels();
            $block .= '• '.($labels[$key] ?? $key)."\n";
        }
        $block .= "\n";

        return $block;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCheckoutSnapshotForOrder(?Store $store): array
    {
        if (! $store)
        {
            return [];
        }

        return [
            'store_id' => $store->id,
            'store_name' => $store->name,
            'payment_methods' => $store->enabledCheckoutPaymentMethods(),
            'payment_method_labels' => array_map(
                static fn (string $k): string => (string) (Store::checkoutPaymentMethodLabels()[$k] ?? $k),
                $store->enabledCheckoutPaymentMethods(),
            ),
            'fulfillment_types' => $store->enabledCheckoutFulfillmentTypes(),
            'fulfillment_labels' => array_map(
                static fn (string $k): string => (string) (Store::checkoutFulfillmentLabels()[$k] ?? $k),
                $store->enabledCheckoutFulfillmentTypes(),
            ),
        ];
    }

    /**
     * Keep collections context on follow-up turns so payment links are preserved.
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    private function resolveForcedFlowRoutingKeyForWhatsApp(array $history, string $incomingBody): ?string
    {
        $incoming = mb_strtolower(trim($incomingBody));
        if ($incoming === '')
        {
            return null;
        }

        $isCollectionsQuestion = (bool) preg_match(
            '/\b(saldo|factura|facturas|deuda|deudor|impaga|impagas|pago|pagos|abonar|abono|link|links|stripe)\b/u',
            $incoming,
        );
        if (! $isCollectionsQuestion)
        {
            return null;
        }

        $recent = array_slice($history, -8);
        foreach ($recent as $item)
        {
            if (($item['direction'] ?? null) !== 'outbound')
            {
                continue;
            }
            $body = mb_strtolower((string) ($item['body'] ?? ''));
            $looksLikeCollectionsMessage = str_contains($body, 'factura')
                || str_contains($body, 'saldo')
                || str_contains($body, 'impag')
                || str_contains($body, 'stripe')
                || str_contains($body, 'link de pago')
                || str_contains($body, 'hosted_invoice_url')
                || (bool) preg_match('/\b\d{4}-\d{4}\b/u', $body);

            if ($looksLikeCollectionsMessage)
            {
                return 'invoices:collections';
            }
        }

        return null;
    }

    private function maybeSendCollectionPaymentLinksFollowUp(
        string $phone,
        ?int $teamId,
        ?int $contactId,
        ?string $forcedFlowRoutingKey,
        string $incomingBody,
        string $assistantMessage,
    ): void {
        if ($teamId === null || $contactId === null || $forcedFlowRoutingKey !== 'invoices:collections')
        {
            return;
        }

        $incoming = mb_strtolower(trim($incomingBody));
        $assistant = mb_strtolower($assistantMessage);

        $asksForDetails = (bool) preg_match('/\b(saldo|factura|facturas|deuda|monto|importe|pago|pagar|link|links|abonar)\b/u', $incoming);
        if (! $asksForDetails)
        {
            return;
        }

        // Avoid duplicate links if model already included them.
        if (str_contains($assistant, 'http://') || str_contains($assistant, 'https://') || str_contains($assistant, 'link de pago'))
        {
            return;
        }

        $linksMessage = app(CollectionAssistantContextService::class)->paymentLinksMessageForContact($contactId, $teamId);
        if (! is_string($linksMessage) || trim($linksMessage) === '')
        {
            return;
        }

        try
        {
            $this->sendWhatsApp($phone, $linksMessage);
            Log::info('Collection follow-up links sent', [
                'phone' => $phone,
                'team_id' => $teamId,
                'contact_id' => $contactId,
            ]);
        } catch (\Throwable $e)
        {
            Log::warning('Collection follow-up links send failed', [
                'phone' => $phone,
                'team_id' => $teamId,
                'contact_id' => $contactId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array{direction: string, body: string}>
     */
    /**
     * @param  array<int, array<string, mixed>>  $history
     * @return array<int, array<string, mixed>>
     */
    private function rejectInternalOnlyHistory(array $history): array
    {
        return array_values(array_filter($history, function ($row): bool
        {
            $meta = $row['metadata'] ?? [];
            if (is_string($meta))
            {
                $decoded = json_decode($meta, true);
                $meta = is_array($decoded) ? $decoded : [];
            }
            if (! is_array($meta))
            {
                return true;
            }

            return empty($meta['internal_only']);
        }));
    }

    /**
     * @param  list<DocumentIngestion|array<string, mixed>>  $ingestions
     */
    private function persistInboundOcrUsage(Conversation $conversation, array $ingestions): void
    {
        $usages = [];
        foreach ($ingestions as $ingestion)
        {
            $meta = is_object($ingestion)
                ? (is_array($ingestion->classification_meta ?? null) ? $ingestion->classification_meta : [])
                : (is_array($ingestion['classification_meta'] ?? null) ? $ingestion['classification_meta'] : []);
            $usage = is_array($meta['ocr_usage'] ?? null) ? $meta['ocr_usage'] : null;
            if (is_array($usage) && (int) ($usage['total_tokens'] ?? 0) > 0)
            {
                $usages[] = $usage;
            }
        }

        if ($usages === [])
        {
            return;
        }

        $metadata = is_array($conversation->metadata) ? $conversation->metadata : [];
        $metadata['ocr_usage'] = count($usages) === 1 ? $usages[0] : [
            'model' => (string) ($usages[0]['model'] ?? ''),
            'prompt_tokens' => (int) array_sum(array_column($usages, 'prompt_tokens')),
            'completion_tokens' => (int) array_sum(array_column($usages, 'completion_tokens')),
            'total_tokens' => (int) array_sum(array_column($usages, 'total_tokens')),
        ];
        $conversation->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    private function persistInternalInboxNote(string $to, string $body, ?array $metadata = null, ?string $from = null): void
    {
        $cleanTo = preg_replace('/[^0-9]/', '', $to) ?? '';
        $cleanFrom = preg_replace('/[^0-9]/', '', (string) (
            $from
            ?: $this->team?->getWhatsAppFrom()
            ?: ($this->config['whatsapp_from'] ?? '')
        )) ?? '';
        if ($cleanTo === '' || trim($body) === '')
        {
            return;
        }

        $alreadyNoted = Conversation::query()
            ->where('channel', 'whatsapp')
            ->where('to', $cleanTo)
            ->where('status', 'internal')
            ->where('body', $body)
            ->exists();
        if ($alreadyNoted)
        {
            return;
        }

        Conversation::create([
            'message_sid' => 'wa_internal_'.uniqid('', true),
            'channel' => 'whatsapp',
            'from' => $cleanFrom,
            'to' => $cleanTo,
            'body' => $body,
            'status' => 'internal',
            'direction' => 'outbound',
            'user_id' => null,
            'metadata' => array_merge([
                'internal_only' => true,
                'source' => 'assistant_category_assignment',
            ], $metadata ?? []),
        ]);
    }

    /**
     * @param  array{description?: string, code?: string, brand?: string, oem?: string}  $part
     * @return array{description?: string, code?: string, brand?: string, oem?: string, catalog_name?: string}
     */
    private function appendCatalogMatchToSparePart(int $teamId, array $part): array
    {
        $needles = array_values(array_filter([
            trim((string) ($part['code'] ?? '')),
            trim((string) ($part['oem'] ?? '')),
        ]));
        if ($needles === [])
        {
            return $part;
        }

        $product = Product::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where(function ($query) use ($needles)
            {
                $query->whereIn('code', $needles)
                    ->orWhereIn('oem', $needles)
                    ->orWhereIn('barcode', $needles);
            })
            ->first();

        if ($product?->name)
        {
            $part['catalog_name'] = trim((string) $product->name);
        }

        return $part;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{direction: string, body: string}>
     */
    private function conversationRowsToPromptHistory(array $rows): array
    {
        $out = [];
        foreach ($this->rejectInternalOnlyHistory($rows) as $row)
        {
            $direction = ($row['direction'] ?? '') === 'inbound' ? 'inbound' : 'outbound';
            $body = trim((string) ($row['body'] ?? ''));
            if ($body === '')
            {
                continue;
            }
            $out[] = [
                'direction' => $direction,
                'body' => $body,
            ];
        }

        return $out;
    }
}
