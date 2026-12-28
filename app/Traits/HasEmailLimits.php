<?php

namespace App\Traits;

use App\Enums\EmailPlan;
use App\Models\Message;
use App\Support\MailerPaygPricing;
use Carbon\Carbon;

trait HasEmailLimits
{
    /**
     * Initialize email limits for a new team
     */
    public function initializeEmailLimits()
    {
        if (! $this->getSetting('email_plan'))
        {
            $this->assignEmailPlan(EmailPlan::FREE, null);
        }
    }

    /**
     * Check if the team can send a specific number of emails
     */
    public function canSendEmails(int $count = 1): bool
    {
        if ($this->hasComplimentaryPlanAccess())
        {
            return true;
        }

        $this->resetLimitsIfNeeded();

        if ($this->contacts()->count() > $this->getContactLimit())
        {
            return false;
        }

        if ($this->allowsMailerOverage())
        {
            return true;
        }

        return $this->hasMailerSendQuota($count);
    }

    public function allowsMailerOverage(): bool
    {
        return $this->getEmailPlan()->isPaid();
    }

    public function getMailerOverageEmails(): int
    {
        if (! $this->allowsMailerOverage())
        {
            return 0;
        }

        $used = $this->getActualEmailUsage()['monthly_used'];
        $limit = (int) $this->getSetting('email_monthly_limit', $this->getEmailPlan()->getMonthlyLimit());

        return max(0, $used - $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMailerUsageSummary(): array
    {
        $this->resetLimitsIfNeeded();
        $remaining = $this->getRemainingEmails();
        $overage = $this->getMailerOverageEmails();

        $plan = $this->getEmailPlan();

        return [
            'plan_id' => $plan->value,
            'plan_name' => $plan->getDisplayName(),
            'subscribers_used' => $this->contacts()->count(),
            'subscribers_limit' => $this->getContactLimit(),
            'emails_used' => $remaining['monthly_used'],
            'emails_included' => $remaining['monthly_limit'],
            'daily_used' => $remaining['daily_used'],
            'daily_limit' => $remaining['daily_limit'],
            'overage_emails' => $overage,
            'allows_overage' => $this->allowsMailerOverage(),
            'amount_due_cents' => MailerPaygPricing::overageDueCents($overage, $this),
            'price_per_email' => MailerPaygPricing::pricePerEmail($this),
            'currency' => MailerPaygPricing::currency(),
            'custom_sender_allowed' => $this->allowsCustomMessageSender(),
        ];
    }

    public function hasMailerSendQuota(int $count = 1): bool
    {
        $this->resetLimitsIfNeeded();

        if ($this->hasMonthlyEmailsAvailable($count) && $this->hasDailyEmailsAvailable($count))
        {
            return true;
        }

        return $this->getPurchasedMailerCredits() >= $count
            && $this->hasDailyEmailsAvailable($count);
    }

    public function getPurchasedMailerCredits(): int
    {
        return max(0, (int) $this->getSetting('mailer_credits_purchased', 0));
    }

    public function addMailerCreditsFromPurchase(int $credits): void
    {
        if ($credits < 1)
        {
            return;
        }

        $current = $this->getPurchasedMailerCredits();
        $this->setSetting('mailer_credits_purchased', $current + $credits, ['type' => 'integer', 'group' => 'email']);
        $this->unsetRelation('settings');

        if ($this->getEmailPlan() === EmailPlan::FREE)
        {
            $this->assignEmailPlan(EmailPlan::PAYG, null);
        }
    }

    public function consumePurchasedMailerCredits(int $credits): bool
    {
        if ($credits < 1)
        {
            return true;
        }

        $current = $this->getPurchasedMailerCredits();
        if ($current < $credits)
        {
            return false;
        }

        $this->setSetting('mailer_credits_purchased', $current - $credits, ['type' => 'integer', 'group' => 'email']);
        $this->unsetRelation('settings');

        return true;
    }

    public function getSendableEmailCount(): int
    {
        $this->resetLimitsIfNeeded();

        $remaining = $this->getRemainingEmails();
        $fromPlan = 0;
        if ($this->hasDailyEmailsAvailable(1))
        {
            $fromPlan = $remaining['monthly_remaining'];
        }

        return $fromPlan + $this->getPurchasedMailerCredits();
    }

    /**
     * Record a successfully sent campaign email against monthly quota or prepaid credits.
     */
    public function recordSuccessfulMailerSend(int $count = 1): bool
    {
        return $this->incrementEmailUsage($count);
    }

    /**
     * Check monthly email availability
     */
    public function hasMonthlyEmailsAvailable(int $emailsToSend = 1): bool
    {
        $this->resetLimitsIfNeeded();
        $monthlyUsed = (int) $this->getSetting('email_monthly_used', 0);
        $monthlyLimit = (int) $this->getSetting('email_monthly_limit', 10000);

        $remaining = $monthlyLimit - $monthlyUsed;

        return $remaining >= $emailsToSend;
    }

    /**
     * Check daily email availability
     */
    public function hasDailyEmailsAvailable(int $emailsToSend = 1): bool
    {
        $this->resetLimitsIfNeeded();
        $dailyLimit = (int) $this->getSetting('email_daily_limit', 500);

        // SCALE plan has no daily limit (null or very high limit)
        if ($dailyLimit <= 0 || $dailyLimit >= 999999)
        {
            return true;
        }

        $dailyUsed = (int) $this->getSetting('email_daily_used', 0);
        $remaining = $dailyLimit - $dailyUsed;

        return $remaining >= $emailsToSend;
    }

    /**
     * Check contact limit
     */
    public function canAddContacts(int $contactsToAdd = 1): bool
    {
        $currentContacts = $this->contacts()->count();
        $contactLimit = $this->getContactLimit();

        return ($currentContacts + $contactsToAdd) <= $contactLimit;
    }

    /**
     * Increment email usage
     */
    public function incrementEmailUsage(int $count = 1): bool
    {
        if (! $this->canSendEmails($count))
        {
            return false;
        }

        // Increment monthly usage
        $monthlyUsed = (int) $this->getSetting('email_monthly_used', 0);
        $this->setSetting('email_monthly_used', $monthlyUsed + $count, ['type' => 'integer', 'group' => 'email']);

        // Increment daily usage
        $dailyUsed = (int) $this->getSetting('email_daily_used', 0);
        $this->setSetting('email_daily_used', $dailyUsed + $count, ['type' => 'integer', 'group' => 'email']);

        return true;
    }

    /**
     * Get remaining email counts
     */
    public function getRemainingEmails(): array
    {
        $this->resetLimitsIfNeeded();

        $monthlyLimit = (int) $this->getSetting('email_monthly_limit', 10000);
        $dailyLimit = (int) $this->getSetting('email_daily_limit', 500);

        // Get actual usage from database instead of settings
        $actualUsage = $this->getActualEmailUsage();
        $monthlyUsed = $actualUsage['monthly_used'];
        $dailyUsed = $actualUsage['daily_used'];

        $dailyRemaining = ($dailyLimit <= 0 || $dailyLimit >= 999999)
            ? null // No daily limit for SCALE plan
            : max(0, $dailyLimit - $dailyUsed);

        return [
            'monthly_limit' => $monthlyLimit,
            'monthly_used' => $monthlyUsed,
            'monthly_remaining' => max(0, $monthlyLimit - $monthlyUsed),
            'daily_limit' => ($dailyLimit >= 999999) ? null : $dailyLimit,
            'daily_used' => $dailyUsed,
            'daily_remaining' => $dailyRemaining,
        ];
    }

    /**
     * Check if team is over any limits
     */
    public function isOverLimits(): array
    {
        $remaining = $this->getRemainingEmails();
        $contactsCount = $this->contacts()->count();
        $contactLimit = $this->getContactLimit();

        $overMonthly = $remaining['monthly_remaining'] <= 0;
        $overDaily = $remaining['daily_remaining'] !== null && $remaining['daily_remaining'] <= 0;
        $overContacts = $contactsCount > $contactLimit;

        return [
            'over_monthly' => $overMonthly,
            'over_daily' => $overDaily,
            'over_contacts' => $overContacts,
            'can_send' => ! $overMonthly && ! $overDaily && ! $overContacts,
        ];
    }

    /**
     * Reset monthly limits if needed
     */
    public function resetMonthlyLimits(): void
    {
        $this->setSetting('email_monthly_used', 0, ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('email_monthly_reset_at', now()->addMonth()->toISOString(), ['type' => 'string', 'group' => 'email']);
    }

    /**
     * Reset daily limits if needed
     */
    public function resetDailyLimits(): void
    {
        $this->setSetting('email_daily_used', 0, ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('email_daily_reset_date', now()->toDateString(), ['type' => 'string', 'group' => 'email']);
    }

    /**
     * Reset limits if the reset dates have passed
     */
    private function resetLimitsIfNeeded(): void
    {
        $now = now();

        // Reset monthly limits if needed
        $monthlyResetAt = $this->getSetting('email_monthly_reset_at');
        if (! $monthlyResetAt || $now->gte(Carbon::parse($monthlyResetAt)))
        {
            $this->resetMonthlyLimits();
        }

        // Reset daily limits if needed
        $dailyResetDate = $this->getSetting('email_daily_reset_date');
        if (! $dailyResetDate || $now->toDateString() !== $dailyResetDate)
        {
            $this->resetDailyLimits();
        }
    }

    /**
     * Assign an email plan to the team
     */
    public function assignEmailPlan(EmailPlan $plan, ?int $assignedByUserId = null): void
    {
        // Verify admin user if provided
        if ($assignedByUserId)
        {
            $assignedBy = \App\Models\User::find($assignedByUserId);
            if (! $assignedBy || ! $assignedBy->hasRole('admin'))
            {
                throw new \Exception('Only admin users can assign email plans');
            }
        }

        $this->setSetting('email_plan', $plan->value, ['type' => 'string', 'group' => 'email']);
        $this->setSetting('email_monthly_limit', $plan->getMonthlyLimit(), ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('email_daily_limit', $plan->getDailyLimit(), ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('contact_limit', $plan->getContactLimit(), ['type' => 'integer', 'group' => 'email']);

        if ($assignedByUserId)
        {
            $this->setSetting('email_plan_assigned_by', $assignedByUserId, ['type' => 'integer', 'group' => 'email']);
        }

        $this->setSetting('email_plan_assigned_at', now()->toISOString(), ['type' => 'string', 'group' => 'email']);

        // Reset usage counters
        $this->setSetting('email_monthly_used', 0, ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('email_daily_used', 0, ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('email_monthly_reset_at', now()->addMonth()->toISOString(), ['type' => 'string', 'group' => 'email']);
        $this->setSetting('email_daily_reset_date', now()->toDateString(), ['type' => 'string', 'group' => 'email']);
    }

    /**
     * Get the current email plan
     */
    public function getEmailPlan(): EmailPlan
    {
        $planValue = $this->getSetting('email_plan', 'free');

        return EmailPlan::from($planValue);
    }

    /**
     * Teams on the complimentary list skip checkout and see every plan feature.
     */
    public function hasComplimentaryPlanAccess(): bool
    {
        $ids = config('humano_pricing.plan_access_team_ids', []);
        if (! is_array($ids) || $ids === [])
        {
            return false;
        }

        return in_array((int) $this->id, array_map('intval', $ids), true);
    }

    /**
     * Per-message From is a Foundation and Scale feature, and is always on for complimentary teams.
     */
    public function allowsCustomMessageSender(): bool
    {
        if ($this->hasComplimentaryPlanAccess())
        {
            return true;
        }

        return $this->getEmailPlan()->allowsCustomMessageSender();
    }

    /**
     * Scale and complimentary teams use the fast scheduler. Complimentary teams still wait out an adaptive gap.
     */
    public function sendsMailerWithoutSpacing(): bool
    {
        if ($this->hasComplimentaryPlanAccess())
        {
            return true;
        }

        return $this->getEmailPlan() === EmailPlan::SCALE;
    }

    public function mailerSendSpacingSeconds(): float
    {
        if ($this->sendsMailerWithoutSpacing())
        {
            return max(0, (float) config('services.email.delay.fast_spacing_seconds', 0));
        }

        return $this->getEmailPlan()->sendSpacingSeconds();
    }

    /**
     * Addresses with no prior send wait out the cold gap. The fast plan uses that same gap after the opening.
     */
    public function mailerSpacingSecondsForContact(bool $previouslyReached): float
    {
        if ($this->sendsMailerWithoutSpacing() && ! $previouslyReached)
        {
            return max(1, (float) config('services.email.delay.cold_spacing_seconds', 30));
        }

        return $this->mailerSendSpacingSeconds();
    }

    /**
     * Complimentary sends follow a stored gap: slow at the start, longer after a bounce, never faster than the cap.
     */
    public function usesAdaptiveMailerPace(): bool
    {
        return $this->hasComplimentaryPlanAccess();
    }

    public function mailerAdaptiveFloorSeconds(): int
    {
        return max(1, (int) config('services.email.delay.adaptive_min_seconds', 12));
    }

    public function mailerAdaptiveCeilingSeconds(): int
    {
        return max($this->mailerAdaptiveFloorSeconds(), (int) config('services.email.delay.adaptive_max_seconds', 900));
    }

    /**
     * Gap for a complimentary contact who already received a previous news.
     */
    public function mailerConfirmedSpacingSeconds(): int
    {
        return max(1, (int) config('services.email.delay.confirmed_spacing_seconds', 12));
    }

    /**
     * Complimentary gap from delivery history. Lower priority is safer and faster.
     */
    public function mailerSpacingSecondsForPriority(int $priority): int
    {
        return match (max(0, min(3, $priority)))
        {
            0 => $this->mailerConfirmedSpacingSeconds(),
            1 => max(1, (int) config('services.email.delay.confirmed_error_spacing_seconds', 20)),
            2 => max(1, (int) config('services.email.delay.unconfirmed_spacing_seconds', 20)),
            default => max(1, (int) config('services.email.delay.error_spacing_seconds', 60)),
        };
    }

    public function mailerAdaptiveSpacingSeconds(): int
    {
        $stored = $this->getSetting('mailer_adaptive_spacing_seconds');
        $start = max(
            $this->mailerAdaptiveFloorSeconds(),
            (int) config('services.email.delay.adaptive_start_seconds', 30),
        );
        $seconds = ($stored === null || $stored === '') ? $start : (int) $stored;

        return min($this->mailerAdaptiveCeilingSeconds(), max($this->mailerAdaptiveFloorSeconds(), $seconds));
    }

    public function noteAdaptiveMailerBounce(): int
    {
        $this->storeAdaptiveMailerCounter(0);
        $current = $this->mailerAdaptiveSpacingSeconds();
        $factor = max(2, (int) config('services.email.delay.adaptive_bounce_factor', 2));
        $next = min($this->mailerAdaptiveCeilingSeconds(), $current * $factor);
        if ($next === $current)
        {
            return $current;
        }

        $this->storeAdaptiveMailerPace($next);
        $this->reflowAdaptiveMailerPace();

        return $next;
    }

    public function noteAdaptiveMailerSuccess(): int
    {
        $current = $this->mailerAdaptiveSpacingSeconds();
        if ($current <= $this->mailerAdaptiveFloorSeconds())
        {
            $this->storeAdaptiveMailerCounter(0);

            return $current;
        }

        $streak = (int) $this->getSetting('mailer_adaptive_success_streak', 0) + 1;
        $needed = max(1, (int) config('services.email.delay.adaptive_success_streak', 10));
        if ($streak < $needed)
        {
            $this->storeAdaptiveMailerCounter($streak);

            return $current;
        }

        $factor = (float) config('services.email.delay.adaptive_success_factor', 0.8);
        $next = (int) round($current * ($factor > 0 && $factor < 1 ? $factor : 0.8));
        $next = min($this->mailerAdaptiveCeilingSeconds(), max($this->mailerAdaptiveFloorSeconds(), $next));
        $this->storeAdaptiveMailerCounter(0);
        if ($next === $current)
        {
            return $current;
        }

        $this->storeAdaptiveMailerPace($next);
        $this->reflowAdaptiveMailerPace();

        return $next;
    }

    /**
     * Gap before the next fast-plan send. The first sends of a start or resume wait longer.
     */
    public function mailerFastGapSeconds(int $index, int $priority = 2): int
    {
        if ($this->usesAdaptiveMailerPace())
        {
            return $this->mailerSpacingSecondsForPriority($priority);
        }

        $steady = max(1, (int) round($this->mailerSpacingSecondsForContact(false)));
        $opening = max($steady, (int) config('services.email.delay.opening_spacing_seconds', 60));
        $openingCount = max(0, (int) config('services.email.delay.opening_sends', 10));

        if ($index < $openingCount)
        {
            return $this->mailerNextGapSeconds($opening);
        }

        return $this->mailerNextGapSeconds($steady);
    }

    /**
     * Slowest average gap between two sends of the same news. Longer plans are pulled up to this.
     */
    public function mailerMaxAverageSpacingSeconds(): int
    {
        return max(60, (int) config('services.email.delay.max_average_spacing_seconds', 300));
    }

    /**
     * Keep a gap that is already faster than the cap. A slower gap becomes a random draw around the cap.
     */
    public function mailerNextGapSeconds(int $spacingSeconds): int
    {
        $spacing = max(0, $spacingSeconds);
        $cap = $this->mailerMaxAverageSpacingSeconds();
        if ($spacing < $cap)
        {
            return $spacing;
        }

        $ratio = (float) config('services.email.delay.spacing_jitter_ratio', 0.4);
        if ($ratio <= 0)
        {
            return $cap;
        }

        $ratio = min(0.9, $ratio);
        $low = max(1, (int) round($cap * (1 - $ratio)));
        $high = max($low, (int) round($cap * (1 + $ratio)));

        return random_int($low, $high);
    }

    public function mailerPaceTextForSpacing(float $spacingSeconds): string
    {
        $seconds = (int) round($spacingSeconds);
        if ($seconds < 1)
        {
            return 'Inmediata';
        }

        $perHour = (int) max(1, round(3600 / $seconds));

        return $perHour.' envíos por hora';
    }

    public function mailerSendPaceText(): string
    {
        if ($this->usesAdaptiveMailerPace())
        {
            return $this->mailerPaceTextForSpacing($this->mailerSpacingSecondsForPriority(2));
        }

        if ($this->sendsMailerWithoutSpacing())
        {
            return $this->mailerPaceTextForSpacing($this->mailerSpacingSecondsForContact(false));
        }

        return $this->mailerPaceTextForSpacing($this->mailerSendSpacingSeconds());
    }

    public function mailerSendJitterSeconds(): int
    {
        return 0;
    }

    public function mailerMinHoursOverride(): ?int
    {
        $value = $this->getSetting('mailer_min_hours_between_emails');
        if ($value === null || $value === '')
        {
            return null;
        }

        return max(0, (int) $value);
    }

    public function mailerMinHoursBetweenEmails(): int
    {
        return $this->mailerMinHoursOverride()
            ?? (int) config('mailer.campaigns.default_min_hours_between_emails', 48);
    }

    public function mailerGapRespectsSender(): bool
    {
        return $this->mailerPreference('mailer_gap_by_sender', true);
    }

    public function mailerTracksOpens(): bool
    {
        return $this->mailerPreference('mailer_enable_open_tracking', true);
    }

    public function mailerTracksClicks(): bool
    {
        return $this->mailerPreference('mailer_enable_click_tracking', true);
    }

    public function mailerShowsUnsubscribe(): bool
    {
        return $this->mailerPreference('mailer_show_unsubscribe', true);
    }

    public function mailerSkipsWeekends(): bool
    {
        return $this->mailerPreference('mailer_skip_weekends', false);
    }

    public function mailerUsesContactBusinessHours(): bool
    {
        return $this->mailerPreference('mailer_use_contact_business_hours', false);
    }

    public function mailerBusinessHoursStart(): string
    {
        return $this->mailerClockSetting('mailer_business_hours_start', '09:00');
    }

    public function mailerBusinessHoursEnd(): string
    {
        return $this->mailerClockSetting('mailer_business_hours_end', '16:00');
    }

    private function mailerClockSetting(string $key, string $default): string
    {
        $value = trim((string) $this->getSetting($key, $default));
        if (preg_match('/^\d{2}:\d{2}$/', $value) !== 1)
        {
            return $default;
        }

        return $value;
    }

    public function hasMailerPreference(string $key): bool
    {
        $value = $this->getSetting($key);

        return $value !== null && $value !== '';
    }

    private function mailerPreference(string $key, bool $default): bool
    {
        if (! $this->hasMailerPreference($key))
        {
            return $default;
        }

        return (bool) $this->getSetting($key);
    }

    public function mailerCreateBatch(): int
    {
        if ($this->sendsMailerWithoutSpacing())
        {
            return (int) config('services.email.processing.fast_deliveries_per_campaign_run', 1000);
        }

        return $this->getEmailPlan()->sendCreateBatch();
    }

    public function mailerDispatchBatch(): int
    {
        if ($this->usesAdaptiveMailerPace())
        {
            $spacing = min(
                $this->mailerSpacingSecondsForPriority(0),
                $this->mailerSpacingSecondsForPriority(1),
                $this->mailerSpacingSecondsForPriority(2),
                $this->mailerSpacingSecondsForPriority(3),
            );

            return max(1, (int) floor(60 / max(1, $spacing)));
        }

        if ($this->sendsMailerWithoutSpacing())
        {
            $spacing = max(1, (int) round($this->mailerSpacingSecondsForContact(false)));

            return max(1, (int) floor(60 / $spacing));
        }

        return $this->getEmailPlan()->sendDispatchBatch();
    }

    private function storeAdaptiveMailerPace(int $seconds): void
    {
        $this->setSetting('mailer_adaptive_spacing_seconds', $seconds, [
            'type' => 'integer',
            'group' => 'mailer',
        ]);
    }

    private function storeAdaptiveMailerCounter(int $streak): void
    {
        $this->setSetting('mailer_adaptive_success_streak', $streak, [
            'type' => 'integer',
            'group' => 'mailer',
        ]);
    }

    private function reflowAdaptiveMailerPace(): void
    {
        Message::withoutGlobalScopes()
            ->where('team_id', $this->id)
            ->where('status_id', 1)
            ->orderBy('id')
            ->get()
            ->each(function (Message $message): void
            {
                $message->reschedulePendingDeliveries();
            });
    }

    /**
     * Get contact limit
     */
    public function getContactLimit(): int
    {
        return (int) $this->getSetting('contact_limit', 10000);
    }

    /**
     * Get email plan configuration details
     */
    public function getEmailPlanConfig(): array
    {
        $plan = $this->getEmailPlan();
        $remaining = $this->getRemainingEmails();

        $assignedAt = $this->getSetting('email_plan_assigned_at');
        $assignedByUserId = $this->getSetting('email_plan_assigned_by');
        $assignedBy = $assignedByUserId ? \App\Models\User::find($assignedByUserId) : null;

        return array_merge($plan->getConfig(), $remaining, [
            'purchased_credits' => $this->getPurchasedMailerCredits(),
            'sendable_remaining' => $this->getSendableEmailCount(),
            'assigned_at' => $assignedAt ? Carbon::parse($assignedAt) : null,
            'assigned_by' => $assignedBy?->name,
        ]);
    }

    /**
     * Get details about who and when assigned the plan
     */
    public function getPlanDetails(): array
    {
        $assignedByUserId = $this->getSetting('email_plan_assigned_by');
        $assignedBy = $assignedByUserId ? \App\Models\User::find($assignedByUserId) : null;
        $assignedAt = $this->getSetting('email_plan_assigned_at');
        $monthlyResetAt = $this->getSetting('email_monthly_reset_at');
        $dailyResetDate = $this->getSetting('email_daily_reset_date');

        return [
            'plan' => $this->getEmailPlan(),
            'assigned_by' => $assignedBy,
            'assigned_at' => $assignedAt ? Carbon::parse($assignedAt) : null,
            'monthly_reset_at' => $monthlyResetAt ? Carbon::parse($monthlyResetAt) : null,
            'daily_reset_date' => $dailyResetDate,
        ];
    }

    /**
     * Get actual email usage from message_deliveries table (REAL data)
     */
    public function getActualEmailUsage(): array
    {
        $now = now();

        // Monthly usage from actual sent emails (only past sent_at, not scheduled)
        $monthlyUsed = $this->messageDeliveries()
            ->whereNotNull('sent_at')
            ->where('sent_at', '<=', $now) // Only count emails already sent
            ->where('sent_at', '>=', $now->copy()->startOfMonth())
            ->count();

        // Daily usage from actual sent emails (only past sent_at, not scheduled)
        $dailyUsed = $this->messageDeliveries()
            ->whereNotNull('sent_at')
            ->where('sent_at', '<=', $now) // Only count emails already sent
            ->where('sent_at', '>=', $now->copy()->startOfDay())
            ->count();

        return [
            'monthly_used' => $monthlyUsed,
            'daily_used' => $dailyUsed,
        ];
    }

    /**
     * Sync settings usage with actual database usage
     */
    public function syncEmailUsage(): void
    {
        $actual = $this->getActualEmailUsage();

        $this->setSetting('email_monthly_used', $actual['monthly_used'], ['type' => 'integer', 'group' => 'email']);
        $this->setSetting('email_daily_used', $actual['daily_used'], ['type' => 'integer', 'group' => 'email']);
    }
}
