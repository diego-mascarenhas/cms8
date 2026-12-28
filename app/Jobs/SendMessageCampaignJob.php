<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\MessageDelivery;
use App\Traits\ConfiguresTeamMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendMessageCampaignJob implements ShouldQueue
{
    use ConfiguresTeamMail, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The message delivery instance.
     *
     * @var \App\Models\MessageDelivery
     */
    public $messageDelivery;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The maximum number of seconds the job should run.
     *
     * @var int
     */
    public $timeout = 120;

    /**
     * Manual resend from the deliveries table. Sends even when the message is paused.
     */
    public bool $manualResend = false;

    /**
     * Hourly send while the campaign stays paused for spam.
     */
    public bool $spamProbe = false;

    /**
     * Create a new job instance.
     */
    public function __construct(MessageDelivery $messageDelivery, bool $manualResend = false, bool $spamProbe = false)
    {
        $this->messageDelivery = $messageDelivery;
        $this->manualResend = $manualResend;
        $this->spamProbe = $spamProbe;

        $fallback = config('message_delivery_dispatch.fallback_queue');
        if (is_string($fallback) && $fallback !== '')
        {
            $this->onQueue($fallback);
        }
    }

    /** @return array<int, WithoutOverlapping> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('mailer-delivery-'.$this->messageDelivery->id, $this->timeout + 30))
                ->expireAfter($this->timeout + 30),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle()
    {
        try
        {
            $this->messageDelivery->refresh();
            $this->messageDelivery->load(['contact', 'message', 'message.template', 'team']);

            if ($this->messageDelivery->scheduled_for && $this->messageDelivery->scheduled_for->isFuture())
            {
                $delay = $this->messageDelivery->scheduled_for->diffInSeconds(now());
                $this->release($delay);

                return;
            }

            if (! $this->validateDelivery())
            {
                return;
            }

            $this->messageDelivery->message?->refresh();
            if (! $this->sendWhilePausedIsAllowed() && ! $this->messageDelivery->message?->status_id)
            {
                return;
            }

            if (! $this->messageDelivery->prepareForSending())
            {
                return;
            }

            $this->sendEmail();
        } catch (\Exception $e)
        {
            $this->handleError($e);
            throw $e;
        }
    }

    /**
     * Validate the delivery before sending
     */
    private function validateDelivery(): bool
    {
        if (! $this->messageDelivery->contact?->hasMailableEmail())
        {
            Log::info('Message delivery skipped: No contact or email', [
                'delivery_id' => $this->messageDelivery->id,
            ]);
            $this->discardDeliveryWithoutEmail();

            return false;
        }

        if (! $this->messageDelivery->message)
        {
            Log::info('Message delivery skipped: message missing', [
                'delivery_id' => $this->messageDelivery->id,
            ]);

            return false;
        }

        if (! $this->sendWhilePausedIsAllowed() && ! $this->messageDelivery->message->status_id)
        {
            return false;
        }

        if ($this->messageDelivery->delivered_at)
        {
            return false;
        }

        if (! filter_var(trim((string) $this->messageDelivery->contact->email), FILTER_VALIDATE_EMAIL))
        {
            Log::warning('Message delivery skipped: Invalid email address', [
                'delivery_id' => $this->messageDelivery->id,
                'email' => $this->messageDelivery->contact->email,
            ]);
            $this->messageDelivery->markAsError('Invalid email address');

            return false;
        }

        $team = $this->messageDelivery->team;
        if ($team && ! $team->canSendEmails(1))
        {
            Log::info('Message delivery skipped: mailer quota or credits exhausted', [
                'delivery_id' => $this->messageDelivery->id,
                'team_id' => $team->id,
                'sendable_remaining' => $team->getSendableEmailCount(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Send email using configured provider
     */
    private function sendEmail()
    {
        $mailBabyEnabled = config('services.mailbaby.enabled', false);
        $fallbackToSmtp = config('services.email.fallback_to_smtp', true);

        if ($mailBabyEnabled && config('services.mailbaby.api_key'))
        {
            try
            {
                $this->sendViaMailBabyApi();

                return;
            } catch (\Exception $e)
            {
                Log::warning('MailBaby API failed, falling back to SMTP', [
                    'delivery_id' => $this->messageDelivery->id,
                    'error' => $e->getMessage(),
                ]);

                if ($fallbackToSmtp)
                {
                    $this->sendViaSmtp();

                    return;
                }
                throw $e;
            }
        }

        $this->sendViaSmtp();
    }

    /**
     * Send email via MailBaby API
     */
    private function sendViaMailBabyApi()
    {
        $sender = $this->applyCampaignSender();

        $mailBabyService = app(\App\Services\MailBabyService::class);

        $htmlContent = $this->messageDelivery->getHtmlForContact();
        $fromName = $sender['from_name'];
        $fromEmail = $sender['from_address'];

        if ($fromName === '' || $fromEmail === '')
        {
            throw new \Exception('Mailer sender not configured for this team');
        }

        $emailData = [
            'to' => $this->messageDelivery->contact->email,
            'from' => $fromName.' <'.$fromEmail.'>',
            'subject' => $this->messageDelivery->getSubjectForContact(),
            'body' => $htmlContent,
            'message_id' => $this->messageDelivery->id,
        ];

        $result = $mailBabyService->sendEmail($emailData);

        if (! $result['success'])
        {
            throw new \Exception('MailBaby API request failed: '.($result['error'] ?? 'Unknown error'));
        }

        $this->messageDelivery->update([
            'email_provider' => 'mailbaby',
            'provider_message_id' => $result['message_id'] ?? null,
            'sent_at' => now(),
            'delivered_at' => now(),
            'delivery_status' => 'delivered',
            'status_id' => 2,
            'provider_data' => $result['data'] ?? null,
        ]);

        $this->messageDelivery->team->recordSuccessfulMailerSend();
        $this->messageDelivery->reactMailerPace('success');
        $this->recordEmailAttempt('sent');
        $this->resumeSpamProbeIfAccepted();
    }

    /**
     * Send email via SMTP
     */
    private function sendViaSmtp()
    {
        $this->applyCampaignSender();

        $mailableClass = config('humano-mailer.mailables.message_delivery_mail', \App\Mail\MessageDeliveryMail::class);

        if (! class_exists($mailableClass))
        {
            throw new \Exception("Mailable class {$mailableClass} not found");
        }

        $mailable = new $mailableClass($this->messageDelivery);

        Mail::to($this->messageDelivery->contact->email)->sendNow($mailable);

        $this->messageDelivery->update([
            'email_provider' => 'smtp',
            'sent_at' => now(),
            'delivered_at' => now(),
            'delivery_status' => 'delivered',
            'status_id' => 3,
        ]);

        $this->messageDelivery->team->recordSuccessfulMailerSend();
        $this->messageDelivery->reactMailerPace('success');
        $this->recordEmailAttempt('sent');
        $this->resumeSpamProbeIfAccepted();
    }

    private function recordEmailAttempt(string $status): void
    {
        $contact = $this->messageDelivery->contact;
        $email = is_string($contact?->email) ? $contact->email : '';
        if (! $contact || $email === '')
        {
            return;
        }

        $contact->recordOutboundChannel(
            'email',
            $email,
            null,
            $status,
            (string) ($this->messageDelivery->subject ?? $this->messageDelivery->message?->name ?? ''),
        );
    }

    /**
     * @return array{from_name: string, from_address: string}
     */
    private function applyCampaignSender(): array
    {
        $team = $this->messageDelivery->team;
        $this->configureMailForTeam($team, forMailerCampaigns: true);

        $sender = $this->messageDelivery->message->resolvedMailerSender($team);

        if ($sender['from_name'] !== '')
        {
            Config::set('mail.from.name', $sender['from_name']);
        }
        if ($sender['from_address'] !== '')
        {
            Config::set('mail.from.address', $sender['from_address']);
        }

        return $sender;
    }

    private function discardDeliveryWithoutEmail(): void
    {
        if ($this->messageDelivery->sent_at || $this->messageDelivery->delivered_at)
        {
            return;
        }

        $this->messageDelivery->delete();
    }

    private function sendWhilePausedIsAllowed(): bool
    {
        if ($this->manualResend)
        {
            return true;
        }

        return $this->spamProbe
            && $this->messageDelivery->message?->pause_reason === Message::PAUSE_REASON_SPAM;
    }

    private function resumeSpamProbeIfAccepted(): void
    {
        if (! $this->spamProbe)
        {
            return;
        }

        $this->messageDelivery->message?->refresh();
        $this->messageDelivery->message?->resumeAfterAcceptedSpamProbe();
    }

    /**
     * Handle job errors
     */
    private function handleError(\Exception $e)
    {
        $errorMessage = $e->getMessage();

        Log::error('SendMessageCampaignJob failed', [
            'delivery_id' => $this->messageDelivery->id,
            'error_message' => $errorMessage,
            'error_code' => $e->getCode(),
        ]);

        $this->messageDelivery->markAsError($errorMessage);
    }

    /**
     * The job failed to process.
     */
    public function failed(\Exception $exception)
    {
        Log::error('SendMessageCampaignJob failed permanently', [
            'delivery_id' => $this->messageDelivery->id,
            'error' => $exception->getMessage(),
        ]);

        $this->messageDelivery->markAsError($exception->getMessage());
    }
}
