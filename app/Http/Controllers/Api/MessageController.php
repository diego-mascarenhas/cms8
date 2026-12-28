<?php

namespace App\Http\Controllers\Api;

use App\Enums\MessageDeliverySendProfile;
use App\Http\Controllers\Api\Concerns\ChecksTeamModule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AnalyzeMessageSpamApiRequest;
use App\Http\Requests\Api\GenerateMailerNewsRequest;
use App\Http\Requests\Api\StoreMessageApiRequest;
use App\Http\Requests\Api\TestMessageApiRequest;
use App\Http\Requests\Api\UpdateMessageApiRequest;
use App\Models\Message;
use App\Models\MessageDelivery;
use App\Models\Team;
use App\Services\Mail\CampaignMessageApiService;
use App\Services\Mail\MailerNewsGenerationService;
use App\Services\Mail\MailerSpamAnalysisService;
use App\Services\Mail\MessageCampaignActivationService;
use App\Services\Mail\MessageCampaignTestSendService;
use App\Services\MailBabyService;
use App\Services\MessageDeliveryDispatcher;
use App\Support\MessageTemplateMergeFields;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MessageController extends Controller
{
    use ChecksTeamModule;

    public function __construct(
        private CampaignMessageApiService $campaignMessages,
        private MessageCampaignActivationService $activation,
        private MessageCampaignTestSendService $testSend,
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
            'search' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? CampaignMessageApiService::PER_PAGE);

        $paginator = $this->campaignMessages->paginate($team, $search, $page, $perPage);
        $paginator->setPath($request->url());
        $paginator->appends($request->query());

        $team->loadMissing('settings');
        $items = $paginator->getCollection()
            ->map(fn ($message) => $this->campaignMessages->formatForList($message, $team))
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

    public function dashboard(Request $request): JsonResponse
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
            'period' => 'nullable|integer|in:7,30,90',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->campaignMessages->dashboard($team, (int) ($validated['period'] ?? 30)),
        ]);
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

        $message = $this->campaignMessages->findForTeam($team, $id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->campaignMessages->formatForShow($message, $team),
        ]);
    }

    public function store(StoreMessageApiRequest $request): JsonResponse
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

        $message = $this->persistMessage($request, $team, null);

        return $this->respondAfterPersist($request, $team, $message, 201);
    }

    public function update(UpdateMessageApiRequest $request, int $id): JsonResponse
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

        $existing = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $existing)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $message = $this->persistMessage($request, $team, $existing);

        return $this->respondAfterPersist($request, $team, $message, 200);
    }

    public function destroy(Request $request, int $id): JsonResponse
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

        $message = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $message->delete();

        return response()->json([
            'success' => true,
            'message' => __('Message deleted'),
        ]);
    }

    public function start(Request $request, int $id): JsonResponse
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

        $message = Message::query()
            ->with(['deliveries', 'team.settings', 'campaigns'])
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $result = $this->activation->activate($message, $team);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $result['success']
                ? $this->campaignMessages->formatForShow(
                    $this->campaignMessages->findForTeam($team, $message->id),
                    $team,
                )
                : null,
        ], $result['success'] ? 200 : 400);
    }

    public function pause(Request $request, int $id): JsonResponse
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

        $message = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $result = $this->activation->pause($message);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $result['success']
                ? $this->campaignMessages->formatForShow(
                    $this->campaignMessages->findForTeam($team, $message->id),
                    $team,
                )
                : null,
        ], $result['success'] ? 200 : 500);
    }

    public function test(TestMessageApiRequest $request, int $id): JsonResponse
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

        $message = Message::query()
            ->with(['template', 'team.settings'])
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $email = (string) $request->validated('email');

        try
        {
            $this->testSend->send($message, $request->user(), $team, [$email]);

            return response()->json([
                'success' => true,
                'message' => 'Correo de prueba enviado exitosamente',
                'email' => $email,
            ]);
        } catch (\Exception $e)
        {
            Log::error('API test message send failed', [
                'message_id' => $id,
                'team_id' => $team->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('No se pudo enviar el email de prueba. Por favor, contacte con soporte técnico si el problema persiste.'),
            ], 500);
        }
    }

    public function preview(Request $request, int $id): JsonResponse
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

        $message = Message::query()
            ->with(['template', 'category'])
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $sampleContact = $message->audienceContactsQuery()->first()
            ?? MessageTemplateMergeFields::sampleContact();

        $htmlContent = $message->resolveMailHtml();
        if (trim($htmlContent) !== '')
        {
            $htmlContent = MessageTemplateMergeFields::replace($htmlContent, $sampleContact);
        } else
        {
            $previewText = filled($message->text)
                ? MessageTemplateMergeFields::replace((string) $message->text, $sampleContact)
                : '';
            $htmlContent = '<p>'.e($previewText).'</p>';
        }

        if (! $team->relationLoaded('settings'))
        {
            $team->load('settings');
        }

        $advertisingFooter = $team->getAdvertisingFooter();
        if ($advertisingFooter)
        {
            if (stripos($htmlContent, '</body>') !== false)
            {
                $htmlContent = str_ireplace('</body>', $advertisingFooter.'</body>', $htmlContent);
            } else
            {
                $htmlContent .= $advertisingFooter;
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'html' => $htmlContent,
                'subject' => MessageTemplateMergeFields::replace((string) $message->name, $sampleContact),
                'text' => filled($message->text)
                    ? MessageTemplateMergeFields::replace((string) $message->text, $sampleContact)
                    : null,
            ],
        ]);
    }

    public function deliveries(Request $request, int $id): JsonResponse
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

        $message = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
            'status' => 'nullable|string|in:sent,delivered,opened,clicked,failed,temporary,unsubscribed',
        ]);

        $paginator = $this->campaignMessages->paginateDeliveries(
            $message,
            trim((string) ($validated['search'] ?? '')),
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 10),
            isset($validated['status']) ? (string) $validated['status'] : null,
        );
        $paginator->setPath($request->url());
        $paginator->appends($request->query());

        return response()->json([
            'success' => true,
            'data' => $paginator->getCollection()->values()->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function deliveryLog(Request $request, int $id, int $delivery): JsonResponse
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

        $message = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $row = MessageDelivery::query()
            ->with('contact')
            ->where('message_id', $message->id)
            ->find($delivery);

        if (! $row)
        {
            return response()->json([
                'success' => false,
                'message' => __('Delivery not found'),
            ], 404);
        }

        $record = null;
        if (config('services.mailbaby.api_key'))
        {
            $sentAt = $row->sent_at ?? $row->created_at;
            $record = app(MailBabyService::class)->findDeliveryRecord(
                $row->provider_message_id,
                $row->contact?->email,
                (string) ($row->subject ?? $message->name),
                $sentAt?->copy()->subDay()->format('Y-m-d'),
            );
        }

        return response()->json([
            'success' => true,
            'data' => [
                'found' => (bool) ($record['found'] ?? false),
                'id' => $record['id'] ?? $row->provider_message_id,
                'delivered' => $record['delivered'] ?? null,
                'code' => $record['code'] ?? null,
                'response' => $record['response'] ?? null,
                'created' => $record['created'] ?? null,
                'user' => $record['user'] ?? null,
                'subject' => $record['subject'] ?? $row->subject,
                'subject_variant' => $row->subject_variant,
                'from' => $record['from'] ?? null,
                'to' => $record['to'] ?? $row->contact?->email,
                'email_provider' => $row->email_provider,
                'error_message' => $row->error_message,
                'bounce_reason' => $row->bounce_reason,
            ],
        ]);
    }

    public function resendDelivery(Request $request, int $id, int $delivery): JsonResponse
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

        $message = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $row = MessageDelivery::query()
            ->where('message_id', $message->id)
            ->find($delivery);

        if (! $row)
        {
            return response()->json([
                'success' => false,
                'message' => __('Delivery not found'),
            ], 404);
        }

        $row->loadMissing('contact');
        $email = $row->contact?->email;
        if (! is_string($email) || trim($email) === '')
        {
            return response()->json([
                'success' => false,
                'message' => 'Esa dirección no se puede enviar.',
            ], 422);
        }

        $row->update([
            'status_id' => 1,
            'sent_at' => now(),
            'delivered_at' => null,
            'opened_at' => null,
            'clicked_at' => null,
            'complained_at' => null,
            'bounced_at' => null,
            'delivery_status' => null,
            'error_message' => null,
            'error_type' => null,
            'bounce_type' => null,
            'bounce_reason' => null,
            'provider_message_id' => null,
            'email_provider' => null,
        ]);

        app(MessageDeliveryDispatcher::class)->enqueue(
            delivery: $row,
            profile: MessageDeliverySendProfile::Message,
            withEnqueueJitter: false,
            manualResend: true,
        );

        return response()->json([
            'success' => true,
            'message' => 'El correo se va a reenviar.',
        ]);
    }

    public function sendDelivery(Request $request, int $id, int $delivery): JsonResponse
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

        $message = Message::query()
            ->where('team_id', $team->id)
            ->find($id);

        if (! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $row = MessageDelivery::query()
            ->with('contact')
            ->where('message_id', $message->id)
            ->find($delivery);

        if (! $row)
        {
            return response()->json([
                'success' => false,
                'message' => __('Delivery not found'),
            ], 404);
        }

        if ($row->sent_at && ! $row->sent_at->isFuture())
        {
            return response()->json([
                'success' => false,
                'message' => 'Ese correo ya se envió.',
            ], 422);
        }

        if ((int) $row->status_id === 4)
        {
            return response()->json([
                'success' => false,
                'message' => 'Ese correo ya se intentó.',
            ], 422);
        }

        if ((int) $row->status_id === 3)
        {
            return response()->json([
                'success' => false,
                'message' => 'Ese correo ya se está enviando.',
            ], 422);
        }

        $email = $row->contact?->email;
        if (! is_string($email) || trim($email) === '' || $row->contact->storedChannelValid('email') === false)
        {
            return response()->json([
                'success' => false,
                'message' => 'Esa dirección no se puede enviar.',
            ], 422);
        }

        if (! $team->canSendEmails(1))
        {
            return response()->json([
                'success' => false,
                'message' => 'No hay envíos disponibles.',
            ], 422);
        }

        $row->forceFill([
            'status_id' => 3,
            'scheduled_for' => now(),
            'sent_at' => null,
        ])->save();

        app(MessageDeliveryDispatcher::class)->enqueue(
            delivery: $row,
            profile: MessageDeliverySendProfile::Message,
            withEnqueueJitter: false,
            manualResend: true,
        );

        return response()->json([
            'success' => true,
            'message' => 'El correo se va a enviar.',
        ]);
    }

    private function respondAfterPersist(
        StoreMessageApiRequest|UpdateMessageApiRequest $request,
        Team $team,
        Message $message,
        int $status,
    ): JsonResponse {
        $saveIntent = (string) $request->input('save_intent', 'save');
        if (! in_array($saveIntent, ['save', 'save_send', 'save_schedule'], true))
        {
            $saveIntent = 'save';
        }

        $flash = (string) __('Record saved successfully.');

        if ($saveIntent === 'save_send')
        {
            $fresh = Message::query()
                ->with(['deliveries', 'team.settings', 'campaigns'])
                ->where('team_id', $team->id)
                ->findOrFail($message->id);
            $activation = $this->activation->activate($fresh, $team);
            if (! $activation['success'])
            {
                return response()->json([
                    'success' => false,
                    'message' => $activation['message'],
                    'data' => $this->campaignMessages->formatForShow(
                        $this->campaignMessages->findForTeam($team, $message->id),
                        $team,
                    ),
                ], 400);
            }

            $flash = (string) __('app.message_save_send_success');
        }

        if ($saveIntent === 'save_schedule')
        {
            $message->refresh();
            $dtLabel = $message->scheduled_send_at
                ? $message->scheduled_send_at->clone()->timezone(config('app.timezone'))->locale(app()->getLocale())->translatedFormat('d M Y H:i')
                : '';
            $flash = (string) __('app.message_save_schedule_success', ['datetime' => $dtLabel]);
        }

        return response()->json([
            'success' => true,
            'message' => $flash,
            'data' => $this->campaignMessages->formatForShow(
                $this->campaignMessages->findForTeam($team, $message->id),
                $team,
            ),
        ], $status);
    }

    private function persistMessage(StoreMessageApiRequest|UpdateMessageApiRequest $request, Team $team, ?Message $existing): Message
    {
        $validated = $request->validated();
        $hasDeliveries = $existing !== null
            && MessageDelivery::query()->where('message_id', $existing->id)->exists();

        $typeId = (int) ($validated['type_id'] ?? $existing?->type_id ?? 1);
        $templateId = array_key_exists('template_id', $validated)
            ? (filled($validated['template_id'] ?? null) ? (int) $validated['template_id'] : null)
            : $existing?->template_id;

        $weekdays = null;
        if (array_key_exists('send_allowed_weekdays', $validated) && is_array($validated['send_allowed_weekdays']))
        {
            $weekdaysSorted = array_values(array_unique(array_map('intval', $validated['send_allowed_weekdays'])));
            sort($weekdaysSorted);
            $weekdays = $weekdaysSorted === range(1, 7) ? null : $weekdaysSorted;
        } elseif ($existing !== null)
        {
            $weekdays = $existing->send_allowed_weekdays;
        }

        $mailHtml = null;
        if ($typeId === 1)
        {
            if (array_key_exists('mail_html', $validated) && is_string($validated['mail_html']) && trim($validated['mail_html']) !== '')
            {
                $mailHtml = $validated['mail_html'];
            } elseif (! $hasDeliveries && array_key_exists('template_html', $validated) && is_string($validated['template_html']) && trim($validated['template_html']) !== '')
            {
                $mailHtml = $validated['template_html'];
            } elseif (! $hasDeliveries && $templateId !== null && $templateId > 0)
            {
                $template = \App\Models\Template::query()
                    ->where('team_id', $team->id)
                    ->find($templateId);
                if ($template)
                {
                    $mailHtml = $template->html !== '' ? $template->html : null;
                }
            }
        }

        $messageModel = null;

        DB::transaction(function () use ($request, $validated, $team, $existing, $typeId, $templateId, $weekdays, $mailHtml, &$messageModel): void
        {
            if ($existing)
            {
                $existing = Message::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($existing->id);
            }

            $payload = [
                'team_id' => $team->id,
                'type_id' => $typeId,
            ];

            $metadata = $existing?->metadata ?? [];
            if (isset($validated['subject_alternatives']))
            {
                $alternatives = $validated['subject_alternatives'];
                if ($alternatives === [])
                {
                    unset($metadata['subjects'], $metadata['subject_rotation']);
                } else
                {
                    $subjects = [$validated['name'], ...$alternatives];
                    $metadata['subjects'] = array_combine(array_slice(range('A', 'E'), 0, count($subjects)), $subjects);
                    $metadata['subject_rotation'] = $request->boolean('subject_rotation');
                }
                $payload['metadata'] = $metadata ?: null;
            } elseif (isset($validated['name'], $metadata['subjects']['A']) && $validated['name'] !== $existing?->name)
            {
                $metadata['subjects']['A'] = $validated['name'];
                $payload['metadata'] = $metadata;
            }

            foreach (['name', 'text', 'contact_status_id', 'contact_country_id', 'send_window_start', 'send_window_end'] as $field)
            {
                if (array_key_exists($field, $validated))
                {
                    $payload[$field] = $validated[$field];
                }
            }

            if (array_key_exists('template_id', $validated))
            {
                $payload['template_id'] = $templateId;
            }

            if ($request->has('status_id'))
            {
                $payload['status_id'] = $request->boolean('status_id') ? 1 : 0;
            } elseif ($existing === null)
            {
                $payload['status_id'] = 0;
            }

            foreach (['show_unsubscribe', 'enable_open_tracking', 'enable_click_tracking'] as $flag)
            {
                if ($request->has($flag))
                {
                    $payload[$flag] = $request->boolean($flag) ? 1 : 0;
                } elseif ($existing === null)
                {
                    $payload[$flag] = 1;
                }
            }

            if (array_key_exists('min_hours_between_emails', $validated))
            {
                $payload['min_hours_between_emails'] = max(0, (int) round((float) $validated['min_hours_between_emails']));
            } elseif ($existing === null)
            {
                $payload['min_hours_between_emails'] = 48;
            }

            if ($request->exists('urgent'))
            {
                $payload['urgent'] = $request->boolean('urgent');
            }

            if (array_key_exists('send_allowed_weekdays', $validated) || $existing === null)
            {
                $payload['send_allowed_weekdays'] = $weekdays;
            }

            if (array_key_exists('scheduled_send_at', $validated))
            {
                $payload['scheduled_send_at'] = filled($validated['scheduled_send_at'] ?? null)
                    ? Carbon::parse($validated['scheduled_send_at'], config('app.timezone'))->utc()
                    : null;
            }

            if (array_key_exists('from_name', $validated) || array_key_exists('from_address', $validated))
            {
                $fromName = trim((string) ($validated['from_name'] ?? ''));
                $fromAddress = trim((string) ($validated['from_address'] ?? ''));
                $payload['from_name'] = $fromName !== '' && $fromAddress !== '' ? $fromName : null;
                $payload['from_address'] = $fromName !== '' && $fromAddress !== '' ? $fromAddress : null;
            }

            if ($mailHtml !== null && trim($mailHtml) !== '')
            {
                $payload['mail_html'] = $mailHtml;
            }

            if ($existing)
            {
                $existing->fill($payload);
                $existing->save();
                $messageModel = $existing;
            } else
            {
                $messageModel = Message::create($payload);
            }

            if (array_key_exists('message_category_ids', $validated))
            {
                $messageModel->syncMessageCategories($validated['message_category_ids'] ?? []);
            }
        });

        return $messageModel->fresh();
    }

    public function spamCheck(AnalyzeMessageSpamApiRequest $request, MailerSpamAnalysisService $analyzer, ?int $id = null): JsonResponse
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

        $message = $id === null ? null : Message::query()
            ->with(['template', 'team.settings'])
            ->where('team_id', $team->id)
            ->find($id);

        if ($id !== null && ! $message)
        {
            return response()->json([
                'success' => false,
                'message' => __('Message not found'),
            ], 404);
        }

        $validated = $request->validated();
        $content = [
            'name' => (string) (array_key_exists('name', $validated) ? $validated['name'] : $message?->name),
            'text' => (string) (array_key_exists('text', $validated) ? $validated['text'] : $message?->text),
            'mail_html' => (string) (array_key_exists('mail_html', $validated) ? $validated['mail_html'] : $message?->resolveMailHtml()),
        ];

        try
        {
            $data = $analyzer->analyze($team, $content, $message?->allowsUnsubscribe() ?? $team->mailerShowsUnsubscribe());
        } catch (RuntimeException $exception)
        {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function generate(GenerateMailerNewsRequest $request, MailerNewsGenerationService $generator): JsonResponse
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

        try
        {
            $data = $generator->generate($team, $request->validated(), $request->boolean('include_image', true));
        } catch (RuntimeException $exception)
        {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
