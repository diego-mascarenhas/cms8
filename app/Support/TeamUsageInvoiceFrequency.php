<?php

namespace App\Support;

use App\Enums\TeamBillingFrequency;
use App\Models\Team;
use App\Models\TeamUsageInvoiceAdjustment;
use App\Services\Billing\AssistantSubscriptionService;
use Carbon\Carbon;

class TeamUsageInvoiceFrequency
{
    public const SETTING_KEY = 'usage_invoice_frequency';

    public const PERIOD_STARTS_AT_KEY = 'usage_invoice_period_starts_at';

    public const ANCHOR_DAY_KEY = 'usage_invoice_anchor_day';

    public static function for(Team $team): TeamBillingFrequency
    {
        return TeamBillingFrequency::tryFrom((string) $team->getSetting(self::SETTING_KEY, TeamBillingFrequency::Monthly->value))
            ?? TeamBillingFrequency::Monthly;
    }

    public static function periodStartsAt(Team $team): ?Carbon
    {
        $value = $team->getSetting(self::PERIOD_STARTS_AT_KEY);

        if (! is_string($value) || trim($value) === '')
        {
            return null;
        }

        return Carbon::parse($value);
    }

    public static function anchorDay(Team $team): ?int
    {
        $value = $team->getSetting(self::ANCHOR_DAY_KEY);

        if ($value === null || $value === '')
        {
            return null;
        }

        $day = (int) $value;

        return $day >= 1 && $day <= 31 ? $day : null;
    }

    /**
     * Lock usage billing to the first plan renewal. Later Shop/Mailer/Assistant
     * subscriptions do not move this window.
     */
    public static function rememberCycleFromFirstSubscription(Team $team, Carbon $from): bool
    {
        if (self::periodStartsAt($team) !== null)
        {
            return false;
        }

        self::setPeriodStartsAt($team, $from, false);
        self::setAnchorDay($team, $from->day);

        return true;
    }

    /**
     * First close strictly after $from on the anchor day (same month when still ahead).
     */
    public static function firstCloseAfter(Carbon $from, int $anchorDay): Carbon
    {
        $anchorDay = min(31, max(1, $anchorDay));
        $sameMonthDay = min($anchorDay, $from->daysInMonth);
        $sameMonth = $from->copy()->day($sameMonthDay);

        if ($sameMonth->gt($from))
        {
            return $sameMonth;
        }

        return self::nextMonthlyAnniversary($from, $anchorDay);
    }

    /**
     * Open usage window for the team.
     *
     * Once {@see PERIOD_STARTS_AT_KEY} is seeded, that stored cycle is always
     * authoritative — live Stripe periods must not move the day (e.g. Hosting
     * on the 4th must not override an Assistant seed on the 24th).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function window(Team $team, ?TeamBillingFrequency $frequency = null, ?Carbon $now = null, bool $seedCycle = true): array
    {
        $frequency ??= self::for($team);
        $now = ($now ?? now())->copy();

        if ($frequency === TeamBillingFrequency::Weekly)
        {
            $cycleStart = self::periodStartsAt($team);
            if ($cycleStart !== null)
            {
                return self::weeklyWindow($cycleStart, $now);
            }

            return self::calendarWindow($frequency, $now);
        }

        if ($seedCycle)
        {
            self::ensureCycleSeeded($team);
        }

        $cycleStart = self::periodStartsAt($team);
        if ($cycleStart !== null)
        {
            return self::monthlyWindow($cycleStart, self::anchorDay($team) ?? $cycleStart->day, $now);
        }

        $subscription = self::subscriptionPeriod($team);
        if ($subscription !== null)
        {
            return AssistantSubscriptionService::openMonthlyPeriod($subscription[0], $subscription[1], $now);
        }

        return self::calendarWindow($frequency, $now);
    }

    public static function nextMonthlyAnniversary(Carbon $from, int $anchorDay): Carbon
    {
        $anchorDay = min(31, max(1, $anchorDay));
        $month = $from->month + 1;
        $year = $from->year;
        if ($month > 12)
        {
            $month = 1;
            $year++;
        }

        $day = min($anchorDay, Carbon::create($year, $month, 1)->daysInMonth);

        return $from->copy()->setDate($year, $month, $day);
    }

    public static function previousMonthlyAnniversary(Carbon $closesOn, int $anchorDay): Carbon
    {
        $previous = $closesOn->copy()->subMonthNoOverflow();
        $day = min(min(31, max(1, $anchorDay)), $previous->daysInMonth);

        return $previous->copy()->day($day);
    }

    public static function set(Team $team, TeamBillingFrequency $frequency): void
    {
        $previous = self::for($team);
        $now = now()->copy();

        if ($previous !== $frequency)
        {
            self::closeOpenPeriod($team, $previous, $frequency, $now);
        }

        $team->setSetting(self::SETTING_KEY, $frequency->value, [
            'type' => 'string',
            'group' => 'billing',
        ]);
        $team->unsetRelation('settings');
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function calendarWindow(TeamBillingFrequency $frequency, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();

        if ($frequency === TeamBillingFrequency::Weekly)
        {
            $from = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();

            return [$from, $from->copy()->addWeek()];
        }

        $from = $now->copy()->startOfMonth();

        return [$from, $from->copy()->addMonth()];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function weeklyWindow(Carbon $cycleStart, Carbon $now): array
    {
        $from = $cycleStart->copy()->startOfDay();
        $closesOn = $from->copy()->addWeek();
        $guard = 0;

        while ($closesOn->lte($now) && $guard < 260)
        {
            $from = $closesOn->copy();
            $closesOn = $from->copy()->addWeek();
            $guard++;
        }

        return [$from, $closesOn];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function monthlyWindow(Carbon $cycleStart, int $anchorDay, Carbon $now): array
    {
        $from = $cycleStart->copy();
        $closesOn = self::firstCloseAfter($from, $anchorDay);
        $guard = 0;

        while ($closesOn->lte($now) && $guard < 36)
        {
            $from = $closesOn->copy();
            $closesOn = self::nextMonthlyAnniversary($from, $anchorDay);
            $guard++;
        }

        return [$from, $closesOn];
    }

    /**
     * Closed billing windows that ended at or before $now, starting from $since.
     *
     * @return list<array{from: Carbon, closes_on: Carbon, frequency: TeamBillingFrequency}>
     */
    public static function closedWindows(Team $team, ?Carbon $now = null, ?Carbon $since = null, bool $seedCycle = true): array
    {
        $now = ($now ?? now())->copy();
        $frequency = self::for($team);
        $since = ($since ?? $now->copy()->subMonthsNoOverflow(3))->copy()->startOfDay();
        [$openFrom, $openTo] = self::window($team, $frequency, $now, $seedCycle);
        $windows = [];

        if ($openTo->lte($now) && $openFrom->gte($since))
        {
            $windows[] = [
                'from' => $openFrom->copy(),
                'closes_on' => $openTo->copy(),
                'frequency' => $frequency,
            ];
        }

        $closesOn = $openFrom->copy();
        $anchorDay = $openFrom->day;
        $guard = 0;

        while ($closesOn->gt($since) && $guard < 260)
        {
            $from = $frequency === TeamBillingFrequency::Weekly
                ? $closesOn->copy()->subWeek()
                : self::previousMonthlyAnniversary($closesOn, $anchorDay);

            if ($closesOn->lte($now) && $from->gte($since))
            {
                $windows[] = [
                    'from' => $from->copy(),
                    'closes_on' => $closesOn->copy(),
                    'frequency' => $frequency,
                ];
            }

            $closesOn = $from;
            $guard++;
        }

        usort($windows, fn (array $left, array $right): int => $left['from']->timestamp <=> $right['from']->timestamp);

        return $windows;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public static function subscriptionPeriod(Team $team): ?array
    {
        return app(AssistantSubscriptionService::class)->subscribedUsagePeriod($team);
    }

    /**
     * @return list<array{from: Carbon, closes_on: Carbon, frequency: TeamBillingFrequency}>
     */
    public static function closedCalendarWindows(TeamBillingFrequency $frequency, Carbon $since, Carbon $now): array
    {
        $windows = [];
        $from = $frequency === TeamBillingFrequency::Weekly
            ? $since->copy()->startOfWeek(Carbon::MONDAY)
            : $since->copy()->startOfMonth();
        $guard = 0;

        while ($from->lt($now) && $guard < 260)
        {
            $closesOn = $frequency === TeamBillingFrequency::Weekly
                ? $from->copy()->addWeek()
                : $from->copy()->addMonth();

            if ($closesOn->gt($now))
            {
                break;
            }

            $windows[] = [
                'from' => $from->copy(),
                'closes_on' => $closesOn->copy(),
                'frequency' => $frequency,
            ];
            $from = $closesOn->copy();
            $guard++;
        }

        return $windows;
    }

    private static function closeOpenPeriod(
        Team $team,
        TeamBillingFrequency $previous,
        TeamBillingFrequency $next,
        Carbon $now,
    ): void {
        [$currentFrom] = self::window($team, $previous, $now);
        $nextStart = $now->copy()->startOfDay();

        if ($currentFrom->lt($nextStart))
        {
            TeamUsageInvoiceAdjustment::query()->create([
                'team_id' => $team->id,
                'frequency' => $previous,
                'period_from' => $currentFrom,
                'period_to' => $nextStart,
            ]);
        }

        self::setPeriodStartsAt($team, $nextStart);

        if ($next === TeamBillingFrequency::Monthly)
        {
            self::setAnchorDay($team, $nextStart->day);
        }
    }

    private static function ensureCycleSeeded(Team $team): void
    {
        if (self::periodStartsAt($team) !== null)
        {
            return;
        }

        $subscription = self::subscriptionPeriod($team);
        if ($subscription === null)
        {
            return;
        }

        self::rememberCycleFromFirstSubscription($team, $subscription[0]);
    }

    private static function setPeriodStartsAt(Team $team, Carbon $from, bool $startOfDay = true): void
    {
        $value = $startOfDay ? $from->copy()->startOfDay() : $from->copy();
        $team->setSetting(self::PERIOD_STARTS_AT_KEY, $value->toIso8601String(), [
            'type' => 'string',
            'group' => 'billing',
        ]);
        $team->unsetRelation('settings');
    }

    private static function setAnchorDay(Team $team, int $day): void
    {
        $team->setSetting(self::ANCHOR_DAY_KEY, (string) min(31, max(1, $day)), [
            'type' => 'string',
            'group' => 'billing',
        ]);
        $team->unsetRelation('settings');
    }
}
