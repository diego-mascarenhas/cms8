<?php

namespace App\Models;

use App\Support\MessageSubjectRotation;
use App\Support\MessageTemplateMergeFields;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageDelivery extends Model
{
    use HasFactory;

    protected $fillable = [
        'team_id',
        'message_id',
        'message_version_id',
        'contact_id',
        'campaign_id',
        'subject_variant',
        'subject',
        'smtp_id',
        'sent_at',
        'delivered_at',
        'removed_at',
        'status_id',
        'scheduled_for',
        'email_provider',
        'provider_message_id',
        'delivery_status',
        'bounced_at',
        'opened_at',
        'clicked_at',
        'complained_at',
        'provider_data',
        'error_message',
        'error_type',
        'bounce_type',
        'bounce_reason',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'removed_at' => 'datetime',
        'scheduled_for' => 'datetime',
        'bounced_at' => 'datetime',
        'complained_at' => 'datetime',
        'opened_at' => 'datetime',
        'clicked_at' => 'datetime',
        'provider_data' => 'array',
    ];

    public function team()
    {
        return $this->belongsTo(\App\Models\Team::class);
    }

    public function message()
    {
        return $this->belongsTo(Message::class);
    }

    public function messageVersion(): BelongsTo
    {
        return $this->belongsTo(MessageVersion::class);
    }

    public function contact()
    {
        return $this->belongsTo(\App\Models\Contact::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    public function links()
    {
        return $this->hasMany(MessageDeliveryLink::class, 'message_delivery_id');
    }

    /**
     * Tracking events for this delivery
     */
    public function trackingEvents()
    {
        return $this->hasMany(MessageDeliveryTracking::class, 'message_delivery_id');
    }

    /**
     * Generate a tracking token for this delivery
     */
    public function getTrackingToken()
    {
        return hash('sha256', config('app.key').$this->id);
    }

    public static function findByTrackingToken(string $token): ?self
    {
        if ($token === '')
        {
            return null;
        }

        return static::query()->get()->first(function (self $delivery) use ($token): bool
        {
            return hash_equals($delivery->getTrackingToken(), $token);
        });
    }

    /**
     * Get the tracking URL for open events
     */
    public function getTrackingUrl()
    {
        return \App\Helpers\EmailTrackingHelper::openTrackingUrl($this->getTrackingToken());
    }

    /**
     * Get a tracked URL for click events
     */
    public function getTrackedUrl($originalUrl)
    {
        return \App\Helpers\EmailTrackingHelper::clickTrackingUrl($this->getTrackingToken(), $originalUrl);
    }

    /**
     * Mark as sent (status_id = 1)
     */
    public function markAsSent()
    {
        $this->update([
            'sent_at' => now(),
            'status_id' => 1, // 1 = sent
        ]);
    }

    /**
     * Mark as delivered (status_id = 2)
     */
    public function markAsDelivered()
    {
        $this->update([
            'delivered_at' => now(),
            'status_id' => 2, // 2 = delivered
        ]);
    }

    /**
     * Mark as opened (status_id = 2)
     * Note: Tracking events are now handled in MessageTrackingController to avoid duplication
     */
    public function markAsOpened()
    {
        \Log::info('Trying to mark as opened', ['id' => $this->id, 'opened_at' => $this->opened_at]);
        if (! $this->opened_at)
        {
            $this->update([
                'opened_at' => now(),
                'status_id' => 2, // 2 = opened
            ]);
            \Log::info('Marked as opened', ['id' => $this->id, 'opened_at' => $this->opened_at]);
        } else
        {
            \Log::info('Already opened', ['id' => $this->id, 'opened_at' => $this->opened_at]);
        }
    }

    /**
     * Mark as clicked (status_id = 3)
     */
    public function markAsClicked()
    {
        // Only update clicked_at if it's the first click
        if (! $this->clicked_at)
        {
            $this->update([
                'clicked_at' => now(),
                'status_id' => 3, // 3 = clicked
            ]);
        }
    }

    /**
     * Mark as error (status_id = 4)
     */
    public function markAsError(?string $errorMessage = null)
    {
        // Only set sent_at if it wasn't already set (actual send attempt was made)
        if (! $this->sent_at)
        {
            $this->sent_at = now();
        }
        $this->status_id = 4; // 4 = error
        $this->error_type = 'smtp_error'; // SMTP/sending error (not a bounce)
        $this->error_message = $errorMessage;
        if (is_string($errorMessage) && $errorMessage !== '')
        {
            if (self::failureTextIsTemporary($errorMessage))
            {
                $this->bounce_type = 'soft';
            } elseif (Contact::emailFailureIsPermanent($errorMessage))
            {
                $this->bounce_type = 'hard';
            }
        }

        // Store error message in provider_data for debugging
        if ($errorMessage)
        {
            $providerData = $this->provider_data ?? [];
            $providerData['error'] = $errorMessage;
            $providerData['error_time'] = now()->toISOString();
            $this->provider_data = $providerData;
        }

        $this->save();

        $contact = $this->contact;
        $email = is_string($contact?->email) ? $contact->email : '';
        if ($contact && $email !== '')
        {
            $permanent = is_string($errorMessage) && Contact::emailFailureIsPermanent($errorMessage);
            $contact->recordOutboundChannel(
                'email',
                $email,
                $permanent ? false : null,
                'failed',
                is_string($errorMessage) && $errorMessage !== '' ? $errorMessage : (string) ($this->message?->name ?? ''),
                $permanent ? $errorMessage : null,
            );
            $contact->dropPermanentlyRejectedEmail($errorMessage);
        }

        // Check if this is a critical error and handle campaign pausing
        if ($errorMessage && $this->message)
        {
            $this->message->handleCriticalError($errorMessage, $this->id);
        }

        if ($this->shouldWidenMailerPace($errorMessage))
        {
            $this->reactMailerPace('bounce');
        }
    }

    /**
     * One bounce lengthens the team's pause. A streak of accepted sends shortens it, down to the cap.
     */
    public function reactMailerPace(string $outcome): void
    {
        $team = $this->team;
        if (! $team?->usesAdaptiveMailerPace())
        {
            return;
        }

        $data = $this->provider_data ?? [];
        if (($data['pace_reaction'] ?? null) === $outcome)
        {
            return;
        }

        $data['pace_reaction'] = $outcome;
        $this->provider_data = $data;
        $this->save();

        if ($outcome === 'bounce')
        {
            $team->noteAdaptiveMailerBounce();

            return;
        }

        $team->noteAdaptiveMailerSuccess();
    }

    private function shouldWidenMailerPace(?string $errorMessage): bool
    {
        if (is_string($errorMessage) && Message::isProviderSpamRejection($errorMessage))
        {
            return true;
        }

        if (in_array($this->bounce_type, ['hard', 'complaint', 'block'], true))
        {
            return true;
        }

        if ($this->bounce_type !== 'soft')
        {
            return false;
        }

        $text = mb_strtolower((string) $errorMessage);

        return ! str_contains($text, 'timed out') && ! str_contains($text, 'connection');
    }

    /**
     * A 4xx reply or a full mailbox is still in the relay queue.
     */
    public static function failureTextIsTemporary(string $reason): bool
    {
        $lower = mb_strtolower($reason);
        if ($lower === '' || Contact::emailFailureIsPermanent($reason))
        {
            return false;
        }

        foreach (self::temporaryFailureNeedles() as $needle)
        {
            if (str_contains($lower, $needle))
            {
                return true;
            }
        }

        return preg_match('/\b4\d{2}\b/', $lower) === 1
            && preg_match('/\b5\d{2}\b/', $lower) !== 1;
    }

    /**
     * @return list<string>
     */
    public static function temporaryFailureNeedles(): array
    {
        return [
            'mailbox full',
            'mailbox is full',
            'quota exceeded',
            'over quota',
            'try again',
            'temporary',
            'timed out',
            '4.2.2',
            '4.2.1',
            'greylist',
            'graylist',
            'insufficient system storage',
        ];
    }

    /**
     * The relay accepted the send, or a later open proved it arrived.
     * The API path stores sent_at and leaves delivered_at empty.
     */
    public function countsAsDelivered(): bool
    {
        if ($this->opened_at !== null || $this->clicked_at !== null || $this->delivered_at !== null)
        {
            return true;
        }

        if ((int) $this->status_id === 4)
        {
            return false;
        }

        return $this->sent_at !== null && $this->sent_at->isPast();
    }

    public function countsAsSendFailure(): bool
    {
        if ((int) $this->status_id !== 4)
        {
            return false;
        }

        return $this->opened_at === null && $this->clicked_at === null;
    }

    public function isTemporaryFailure(): bool
    {
        if ((int) $this->status_id !== 4)
        {
            return false;
        }

        if ($this->bounce_type === 'soft')
        {
            return true;
        }

        if (in_array($this->bounce_type, ['hard', 'complaint', 'block'], true))
        {
            return false;
        }

        return self::failureTextIsTemporary(trim((string) $this->error_message.' '.(string) $this->bounce_reason));
    }

    public function failureRecordedAt(): ?Carbon
    {
        if ((int) $this->status_id !== 4)
        {
            return null;
        }

        $moments = [];
        if ($this->bounced_at)
        {
            $moments[] = $this->bounced_at;
        }

        $errorTime = $this->providerErrorTime();
        if ($errorTime)
        {
            $moments[] = $errorTime;
        }

        if ($moments === [])
        {
            return $this->updated_at;
        }

        usort($moments, function (Carbon $left, Carbon $right): int
        {
            return $left->getTimestamp() <=> $right->getTimestamp();
        });

        return $moments[array_key_last($moments)];
    }

    private function providerErrorTime(): ?Carbon
    {
        $data = $this->provider_data;
        if (! is_array($data))
        {
            return null;
        }

        $stamp = $data['error_time'] ?? null;
        if (! is_string($stamp) || $stamp === '')
        {
            return null;
        }

        try
        {
            return Carbon::parse($stamp);
        } catch (\Throwable)
        {
            return null;
        }
    }

    /**
     * Status badge for UI
     */
    public function getStatusBadgeAttribute()
    {
        if ($this->opened_at)
        {
            return '<span class="badge bg-info">Opened</span>';
        }
        if ($this->sent_at)
        {
            return '<span class="badge bg-success">Sent</span>';
        }

        return '<span class="badge bg-warning">Pending</span>';
    }

    /**
     * Prefer the campaign's round-robin slot. For older pending rows and
     * manual sends without a slot, use the delivery id, never queue order.
     */
    public function prepareForSending(): bool
    {
        $version = $this->messageVersion;
        if ($this->message_version_id !== null && ! $version)
        {
            return false;
        }

        if ($this->subject !== null)
        {
            return $this->update(['status_id' => 2]);
        }

        $message = $this->message;
        $subjects = $version
            ? MessageSubjectRotation::subjects($version->metadata, $version->subject)
            : MessageSubjectRotation::subjects($message->metadata, $message->name);
        $variant = null;
        if ($subjects !== [])
        {
            $version ??= MessageVersion::forSending($message);
            $variant = isset($subjects[$this->subject_variant])
                ? $this->subject_variant
                : array_keys($subjects)[($this->id - 1) % count($subjects)];
        }

        $attributes = [
            'message_version_id' => $version?->id,
            'subject_variant' => $variant,
            'subject' => $variant === null
                ? $this->getSubjectForContact()
                : MessageTemplateMergeFields::replace($subjects[$variant], $this->contact),
            'status_id' => 2,
        ];

        $claimed = self::query()->whereKey($this->id)
            ->where('message_version_id', $this->message_version_id)
            ->whereNull('subject')
            ->whereNull('delivered_at')
            ->update($attributes);
        if (! $claimed)
        {
            return false;
        }

        $this->fill($attributes)->syncOriginalAttributes(array_keys($attributes));
        $this->setRelation('messageVersion', $version);

        return true;
    }

    public function getSubjectForContact(): string
    {
        if ($this->subject !== null)
        {
            return $this->subject;
        }

        $subject = $this->messageVersion?->subject ?? $this->message?->name ?? 'Newsletter';

        if (! $this->contact)
        {
            return $subject;
        }

        return MessageTemplateMergeFields::replace($subject, $this->contact);
    }

    public function getPreviewTextForContact(): string
    {
        $text = (string) ($this->message?->text ?? '');

        if ($text === '' || ! $this->contact)
        {
            return $text;
        }

        return MessageTemplateMergeFields::replace($text, $this->contact);
    }

    /**
     * Generate personalized HTML for the contact using the associated message template
     */
    public function getHtmlForContact(bool $includeOpenPixel = true): string
    {
        $templateHtml = $this->messageVersion?->mail_html ?? $this->message?->resolveMailHtml() ?? '';

        if (trim($templateHtml) === '')
        {
            $rawText = (string) ($this->messageVersion?->metadata['fallback_text'] ?? $this->message?->text ?? '');
            $personalizedText = $rawText !== '' && $this->contact
                ? MessageTemplateMergeFields::replace($rawText, $this->contact)
                : $rawText;
            $templateHtml = '<p>'.e($personalizedText).'</p>';
        }

        // Replace all template variables
        $html = $this->replaceEmailVariables($templateHtml, $this->contact, $this->message);

        // Rewrite URLs for click tracking (only for SMTP emails)
        if ($this->shouldEnableClickTracking())
        {
            $html = \App\Helpers\EmailTrackingHelper::rewriteUrlsForTracking($html, $this);
        }

        // Add unsubscribe link
        $html = \App\Helpers\EmailTrackingHelper::addUnsubscribeLink($html, $this);

        if ($includeOpenPixel)
        {
            $html = \App\Helpers\EmailTrackingHelper::addTrackingPixel($html, $this);
        }

        // Get team to check if advertising footer should be added
        $team = $this->message && $this->message->team ? $this->message->team : auth()->user()->currentTeam;

        // Add advertising footer if using system SMTP
        $advertisingFooter = $team ? $team->getAdvertisingFooter() : '';

        // Insert advertising footer before </body> or at the end
        if (stripos($html, '</body>') !== false)
        {
            $html = str_ireplace('</body>', $advertisingFooter.'</body>', $html);
        } else
        {
            $html .= $advertisingFooter;
        }

        return $html;
    }

    /**
     * Check if click tracking should be enabled for this delivery
     */
    private function shouldEnableClickTracking(): bool
    {
        // Enable click tracking for SMTP emails (not for providers that handle it themselves)
        return in_array($this->email_provider, ['smtp', null]) ||
               config('services.email.provider', 'smtp') === 'smtp';
    }

    /**
     * Generate personalized text for WhatsApp campaigns
     */
    public function getTextForWhatsApp(): string
    {
        $messageText = $this->message && $this->message->text
            ? $this->message->text
            : 'Mensaje de prueba';

        if (! $this->contact)
        {
            return $messageText;
        }

        return MessageTemplateMergeFields::replace($messageText, $this->contact);
    }

    /**
     * Replace email template variables with actual values
     */
    private function replaceEmailVariables(string $htmlContent, $contact, $message = null): string
    {
        return MessageTemplateMergeFields::replace($htmlContent, $contact);
    }
}
