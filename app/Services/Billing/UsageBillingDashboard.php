<?php

namespace App\Services\Billing;

use App\Enums\MeetingTranscriptStatus;
use App\Enums\TeamBillingFrequency;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\MailerUsageLog;
use App\Models\MeetingTranscript;
use App\Models\MessageDelivery;
use App\Models\PaidAdUsageLog;
use App\Models\ProspectUsageLog;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\TeamUsageInvoice;
use App\Models\TeamUsageInvoiceAdjustment;
use App\Models\TokenUsageLog;
use App\Models\VoiceRecognitionUsageLog;
use App\Services\TeamBillingUsageSummaryService;
use App\Services\TeamSnapshotService;
use App\Services\TeamStorageUsageStatsService;
use App\Support\DemoTeam;
use App\Support\TeamUsageInvoiceFrequency;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class UsageBillingDashboard
{
    /** @var array<string, Invoice> */
    private array $visibleInvoices = [];

    /** @var array<string, string> */
    private array $hostedInvoiceUrls = [];

    public function __construct(
        private readonly TeamBillingUsageSummaryService $usage,
        private readonly TeamSnapshotService $snapshots,
    ) {}

    /**
     * Dashboard read path. Amounts come from the last capture; this does not
     * recount tokens, WhatsApp, mail, storage, or any other live usage.
     *
     * @return array<string, mixed>
     */
    public function summary(bool $businessOnly): array
    {
        $snapshot = $this->snapshots->latestOfType(
            TeamSnapshot::TYPE_USAGE_BILLING_DASHBOARD,
            $this->snapshotKey($businessOnly),
        );
        $payload = is_array($snapshot?->payload) ? $snapshot->payload : null;

        return $this->normalizeSummary($payload);
    }

    public function capture(): void
    {
        $teamId = (int) Team::query()->orderBy('id')->value('id');

        if ($teamId < 1)
        {
            return;
        }

        foreach ([true, false] as $businessOnly)
        {
            $key = $this->snapshotKey($businessOnly);
            $this->snapshots->store(
                teamId: $teamId,
                type: TeamSnapshot::TYPE_USAGE_BILLING_DASHBOARD,
                payload: $this->buildSummary($businessOnly),
                key: $key,
            );
            $this->snapshots->prune($teamId, TeamSnapshot::TYPE_USAGE_BILLING_DASHBOARD, $key, 12);
        }
    }

    private function snapshotKey(bool $businessOnly): string
    {
        return $businessOnly ? 'business' : 'all';
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function normalizeSummary(?array $payload): array
    {
        $empty = [
            'draft_count' => 0,
            'open_count' => 0,
            'uncollectible_count' => 0,
            'overdue_count' => 0,
            'live_count' => 0,
            'paid_count' => 0,
            'total_label' => '',
            'overdue_total_label' => '',
            'paid_total_label' => '',
            'live_total_label' => '',
            'items' => [],
            'overdue_items' => [],
            'paid_items' => [],
            'live_items' => [],
        ];

        if ($payload === null)
        {
            return $empty;
        }

        foreach ($empty as $key => $default)
        {
            $empty[$key] = $payload[$key] ?? $default;
        }

        return $empty;
    }

    /** @return array<string, mixed> */
    private function buildSummary(bool $businessOnly): array
    {
        $this->reconcileFinalizedUsageDrafts();
        $teams = static function (Builder $query) use ($businessOnly): void
        {
            if ($businessOnly)
            {
                $query->where('personal_team', false)->where('name', '!=', DemoTeam::TEAM_NAME);
            }
        };
        $base = TeamUsageInvoice::query()->whereHas('team', $teams)->with('team:id,name');
        $drafts = (clone $base)->where('status', TeamUsageInvoice::STATUS_DRAFT)
            ->whereNotNull('stripe_invoice_id')->latest('period_to')->latest('id')->get();
        $open = (clone $base)->where('status', TeamUsageInvoice::STATUS_OPEN)->get();
        $cutoff = now()->subDays(7);
        $overdue = $open->filter(fn (TeamUsageInvoice $invoice): bool => ($invoice->issued_at ?? $invoice->period_to)?->lt($cutoff) ?? false)
            ->sortBy(fn (TeamUsageInvoice $invoice) => $invoice->issued_at ?? $invoice->period_to);
        $paid = $this->paidLastMonth(clone $base);
        $live = $this->live(Team::query()->tap($teams));
        $this->rememberInvoiceLinks($drafts->concat($overdue)->concat($paid));

        return [
            'draft_count' => $drafts->count(),
            'open_count' => $open->count(),
            'uncollectible_count' => $base->where('status', TeamUsageInvoice::STATUS_UNCOLLECTIBLE)->count(),
            'overdue_count' => $overdue->count(),
            'live_count' => $live->count(),
            'paid_count' => $paid->count(),
            'total_label' => $this->total($drafts),
            'overdue_total_label' => $this->total($overdue),
            'paid_total_label' => $this->total($paid),
            'live_total_label' => $this->total($live),
            'items' => $this->rows($drafts, 'Borrador'),
            'overdue_items' => $this->rows($overdue, 'Vencida'),
            'paid_items' => $this->rows($paid, 'Cobrada'),
            'live_items' => $this->rows($live),
        ];
    }

    private function paidLastMonth(Builder $base): Collection
    {
        $end = now('Europe/Madrid')->startOfMonth();
        $start = $end->copy()->subMonth();
        $base->whereNotNull('stripe_invoice_id');
        $times = InvoiceSync::query()->where('provider', 'stripe')
            ->whereIn('external_id', (clone $base)->select('stripe_invoice_id'))
            ->where(fn (Builder $query) => $query->where('paid', true)->orWhere('status', 'paid'))
            ->get(['external_id', 'raw_payload'])
            ->mapWithKeys(fn (InvoiceSync $sync): array => [
                $sync->external_id => (int) data_get($sync->raw_payload, 'status_transitions.paid_at'),
            ])->filter(fn (int $time): bool => $time >= $start->timestamp && $time < $end->timestamp);

        return $base->whereIn('stripe_invoice_id', $times->keys())->get()
            ->sortByDesc(fn (TeamUsageInvoice $invoice): int => $times[$invoice->stripe_invoice_id]);
    }

    private function live(Builder $teams): Collection
    {
        $teams->whereNotNull('stripe_id')->where('stripe_id', '!=', '')
            ->whereNotIn('id', config('humano_pricing.usage_invoices.access_team_ids', []))
            ->with('settings');
        $teamModels = $teams->get();
        $rows = collect();

        if ($teamModels->isEmpty())
        {
            return $rows;
        }

        $teamIds = $teamModels->pluck('id')->map(fn ($id): int => (int) $id)->all();
        TeamStorageUsageStatsService::preloadBytesForTeams($teamIds);

        try
        {
            $now = now();
            $issuedKeys = $this->issuedPeriodKeys($teamIds);
            $adjustmentsByTeam = TeamUsageInvoiceAdjustment::query()
                ->pending()
                ->whereIn('team_id', $teamIds)
                ->orderBy('period_from')
                ->get()
                ->groupBy('team_id');
            $candidateIds = $this->teamIdsWithPossibleUsage($teamModels, $now->copy()->subMonthsNoOverflow(2));

            foreach ($teamModels as $team)
            {
                if (! isset($candidateIds[(int) $team->id]))
                {
                    continue;
                }

                $frequency = TeamUsageInvoiceFrequency::for($team);
                [$from, $closes] = TeamUsageInvoiceFrequency::window($team, $frequency, $now, false);
                $windows = $this->dueWindows($team, $now, $issuedKeys, $adjustmentsByTeam->get($team->id, collect()));
                $windows[] = ['from' => $from, 'closes_on' => $closes, 'frequency' => $frequency];
                foreach ($windows as $window)
                {
                    $from = $window['from'];
                    $to = $window['closes_on'];
                    $closed = $to->lte($now);
                    $key = 'usage-dashboard:'.$team->id.':'.$from->timestamp.':'.$to->timestamp.':'.(int) $closed;
                    $amount = Cache::remember($key, $closed ? 900 : 90, function () use ($team, $window, $from, $to, $closed): array
                    {
                        $usage = $closed
                            ? $this->usage->forClosedWindow($team, $from, $to, $window['frequency'])
                            : $this->usage->forOpenWindow($team, $to, $from);

                        return ['billed_cents' => $usage['billed_cents'], 'currency' => $usage['currency']];
                    });
                    if ($amount['billed_cents'] <= 0)
                    {
                        continue;
                    }
                    $row = new TeamUsageInvoice($amount + [
                        'team_id' => $team->id,
                        'period_from' => $from,
                        'period_to' => $to,
                        'status' => $closed ? 'Sin borrador' : 'En curso',
                    ]);
                    $row->setRelation('team', $team);
                    $rows->push($row);
                }
            }
        } finally
        {
            TeamStorageUsageStatsService::flushBytesCache();
        }

        return $rows->sortBy('period_to');
    }

    /**
     * @param  list<int>  $teamIds
     * @return array<string, true>
     */
    private function issuedPeriodKeys(array $teamIds): array
    {
        $keys = [];

        foreach (TeamUsageInvoice::query()->whereIn('team_id', $teamIds)->get(['team_id', 'period_from', 'period_to']) as $invoice)
        {
            if ($invoice->period_from === null || $invoice->period_to === null)
            {
                continue;
            }

            $keys[$this->periodKey((int) $invoice->team_id, $invoice->period_from, $invoice->period_to)] = true;
        }

        return $keys;
    }

    /**
     * @param  array<string, true>  $issuedKeys
     * @param  Collection<int, TeamUsageInvoiceAdjustment>  $adjustments
     * @return list<array{kind: string, frequency: TeamBillingFrequency, from: Carbon, closes_on: Carbon, adjustment: ?TeamUsageInvoiceAdjustment}>
     */
    private function dueWindows(Team $team, Carbon $now, array $issuedKeys, Collection $adjustments): array
    {
        $frequency = TeamUsageInvoiceFrequency::for($team);
        $since = $frequency === TeamBillingFrequency::Weekly
            ? $now->copy()->subWeeks(2)
            : $now->copy()->subMonthsNoOverflow(2);
        $jobs = [];

        foreach (TeamUsageInvoiceFrequency::closedWindows($team, $now, $since, false) as $window)
        {
            if (isset($issuedKeys[$this->periodKey((int) $team->id, $window['from'], $window['closes_on'])]))
            {
                continue;
            }

            $jobs[] = [
                'kind' => TeamUsageInvoice::KIND_CYCLE,
                'frequency' => $window['frequency'],
                'from' => $window['from'],
                'closes_on' => $window['closes_on'],
                'adjustment' => null,
            ];
        }

        foreach ($adjustments as $adjustment)
        {
            if (isset($issuedKeys[$this->periodKey((int) $team->id, $adjustment->period_from, $adjustment->period_to)]))
            {
                continue;
            }

            $jobs[] = [
                'kind' => TeamUsageInvoice::KIND_ADJUSTMENT,
                'frequency' => $adjustment->frequency,
                'from' => $adjustment->period_from->copy(),
                'closes_on' => $adjustment->period_to->copy(),
                'adjustment' => $adjustment,
            ];
        }

        return $jobs;
    }

    private function periodKey(int $teamId, Carbon $from, Carbon $to): string
    {
        return $teamId.'|'.$from->format('Y-m-d H:i:s').'|'.$to->format('Y-m-d H:i:s');
    }

    /**
     * @param  Collection<int, Team>  $teams
     * @return array<int, true>
     */
    private function teamIdsWithPossibleUsage(Collection $teams, Carbon $since): array
    {
        $teamIds = $teams->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $found = [];

        foreach ($teamIds as $teamId)
        {
            if (TeamStorageUsageStatsService::bytesForTeam($teamId) > 0)
            {
                $found[$teamId] = true;
            }
        }

        $this->rememberTeamIds($found, TokenUsageLog::withoutGlobalScopes()->whereIn('team_id', $teamIds)->where('created_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, MessageDelivery::query()->whereIn('team_id', $teamIds)->whereNotNull('sent_at')->where('sent_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, MailerUsageLog::query()->whereIn('team_id', $teamIds)->where('sent_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, ProspectUsageLog::query()->whereIn('team_id', $teamIds)->where('consumed_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, MeetingTranscript::withoutGlobalScope('team')->whereIn('team_id', $teamIds)->where('status', MeetingTranscriptStatus::Ready)->where('created_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, VoiceRecognitionUsageLog::query()->whereIn('team_id', $teamIds)->where('recognized_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, PaidAdUsageLog::query()->whereIn('team_id', $teamIds)->where('created_at', '>=', $since)->distinct()->pluck('team_id'));
        $this->rememberTeamIds($found, TeamUsageInvoiceAdjustment::query()->pending()->whereIn('team_id', $teamIds)->distinct()->pluck('team_id'));

        $numbersByTeam = [];
        foreach ($teams as $team)
        {
            $digits = preg_replace('/\D+/', '', (string) $team->getWhatsAppFrom()) ?? '';
            if ($digits !== '')
            {
                $numbersByTeam[(int) $team->id] = $digits;
            }
        }

        if ($numbersByTeam !== [])
        {
            $fromValues = Conversation::query()
                ->where('channel', 'whatsapp')
                ->where('direction', 'outbound')
                ->whereNotIn('status', ['failed', 'undelivered'])
                ->where('created_at', '>=', $since)
                ->distinct()
                ->pluck('from');

            foreach ($fromValues as $from)
            {
                $fromDigits = preg_replace('/\D+/', '', (string) $from) ?? '';
                foreach ($numbersByTeam as $teamId => $number)
                {
                    if ($fromDigits === $number || str_starts_with((string) $from, $number.':'))
                    {
                        $found[$teamId] = true;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<int, true>  $found
     * @param  Collection<int, mixed>  $teamIds
     */
    private function rememberTeamIds(array &$found, Collection $teamIds): void
    {
        foreach ($teamIds as $teamId)
        {
            $id = (int) $teamId;
            if ($id > 0)
            {
                $found[$id] = true;
            }
        }
    }

    private function rows(Collection $invoices, ?string $status = null): array
    {
        return $invoices->values()->map(fn (TeamUsageInvoice $invoice, int $index): array => [
            'id' => $invoice->id ?? -($index + 1),
            'team_id' => $invoice->team_id,
            'team_name' => $invoice->team?->name ?? 'Team #'.$invoice->team_id,
            'amount' => $this->money((int) $invoice->billed_cents, $invoice->currency),
            'status' => $status ?? $invoice->status,
            'period' => $invoice->period_from?->format('d/m/Y').' – '.$invoice->period_to?->format('d/m/Y'),
            'period_from' => $invoice->period_from?->toIso8601String(),
            'period_to' => $invoice->period_to?->toIso8601String(),
            'stripe_invoice_id' => $invoice->stripe_invoice_id,
            'cms_invoice_id' => $this->visibleInvoiceId($invoice),
            'invoice_url' => $this->invoiceUrl($invoice),
        ])->all();
    }

    /**
     * @param  Collection<int, TeamUsageInvoice>  $invoices
     */
    private function rememberInvoiceLinks(Collection $invoices): void
    {
        $stripeIds = $invoices->pluck('stripe_invoice_id')->filter()->unique()->values();

        if ($stripeIds->isEmpty())
        {
            $this->visibleInvoices = [];
            $this->hostedInvoiceUrls = [];

            return;
        }

        $this->visibleInvoices = Invoice::query()
            ->whereIn('source_reference_id', $stripeIds->all())
            ->get(['id', 'team_id', 'source_reference_id'])
            ->keyBy(fn (Invoice $invoice): string => (string) $invoice->source_reference_id)
            ->all();

        $this->hostedInvoiceUrls = InvoiceSync::withoutGlobalScopes()
            ->where('provider', 'stripe')
            ->whereIn('external_id', $stripeIds->all())
            ->get(['external_id', 'hosted_invoice_url', 'raw_payload'])
            ->mapWithKeys(function (InvoiceSync $sync): array
            {
                $url = trim((string) ($sync->hosted_invoice_url ?: data_get($sync->raw_payload, 'hosted_invoice_url', '')));

                return $url === '' ? [] : [(string) $sync->external_id => $url];
            })
            ->all();
    }

    private function visibleInvoiceId(TeamUsageInvoice $invoice): ?int
    {
        $stripeId = trim((string) $invoice->stripe_invoice_id);
        $visible = $stripeId === '' ? null : ($this->visibleInvoices[$stripeId] ?? null);

        if ($visible instanceof Invoice && auth()->user()?->can('view', $visible))
        {
            return (int) $visible->id;
        }

        return null;
    }

    private function invoiceUrl(TeamUsageInvoice $invoice): ?string
    {
        $stripeId = trim((string) $invoice->stripe_invoice_id);

        if ($stripeId === '')
        {
            return $invoice->team_id ? route('account.rates.edit', $invoice->team_id) : null;
        }

        $visible = $this->visibleInvoices[$stripeId] ?? null;

        if ($visible instanceof Invoice && auth()->user()?->can('view', $visible))
        {
            return route('invoice.show', $visible->id);
        }

        if (filled($this->hostedInvoiceUrls[$stripeId] ?? null))
        {
            return $this->hostedInvoiceUrls[$stripeId];
        }

        $stripeBase = str_starts_with((string) config('cashier.key'), 'pk_test_')
            ? 'https://dashboard.stripe.com/test/invoices/'
            : 'https://dashboard.stripe.com/invoices/';

        return $stripeBase.$stripeId;
    }

    private function total(Collection $invoices): string
    {
        return $invoices->groupBy(fn (TeamUsageInvoice $invoice): string => strtoupper($invoice->currency))
            ->map(fn (Collection $group, string $currency): string => $this->money($group->sum('billed_cents'), $currency))
            ->implode(' · ');
    }

    private function money(int $cents, string $currency): string
    {
        return number_format($cents / 100, 2, ',', '.').' '.strtoupper($currency);
    }

    /**
     * Align usage rows with Stripe and the local invoice, including numbered drafts and archived invoices.
     */
    private function reconcileFinalizedUsageDrafts(): void
    {
        $rows = TeamUsageInvoice::query()
            ->whereIn('status', [TeamUsageInvoice::STATUS_DRAFT, TeamUsageInvoice::STATUS_OPEN])
            ->whereNotNull('stripe_invoice_id')
            ->get(['id', 'stripe_invoice_id', 'status']);

        if ($rows->isEmpty())
        {
            return;
        }

        $stripeIds = $rows->pluck('stripe_invoice_id')->filter()->unique()->values()->all();

        $syncs = InvoiceSync::query()
            ->where('provider', 'stripe')
            ->whereIn('external_id', $stripeIds)
            ->get(['external_id', 'status', 'paid', 'number'])
            ->keyBy('external_id');

        $invoices = Invoice::withoutGlobalScopes()
            ->whereIn('source_reference_id', $stripeIds)
            ->whereNull('deleted_at')
            ->get(['source_reference_id', 'status', 'number'])
            ->keyBy('source_reference_id');

        $archivedIds = Invoice::withoutGlobalScopes()
            ->onlyTrashed()
            ->whereIn('source_reference_id', $stripeIds)
            ->pluck('source_reference_id')
            ->unique();

        foreach ($rows as $row)
        {
            $stripeId = (string) $row->stripe_invoice_id;
            $invoice = $invoices->get($stripeId);
            $status = TeamUsageInvoice::STATUS_DRAFT;

            if ($invoice === null && $archivedIds->contains($stripeId))
            {
                $status = TeamUsageInvoice::STATUS_VOID;
            } else
            {
                $sync = $syncs->get($stripeId);

                if ($sync !== null)
                {
                    $status = $this->usageStatusFromStripe((string) $sync->status, (bool) $sync->paid);
                } elseif ($invoice !== null)
                {
                    $status = $this->usageStatusFromLocalInvoice((int) $invoice->status);
                } else
                {
                    $status = (string) $row->status;
                }

                if ($status === TeamUsageInvoice::STATUS_DRAFT && $invoice !== null)
                {
                    $status = $this->usageStatusFromLocalInvoice((int) $invoice->status);
                }
            }

            if ($status === $row->status)
            {
                continue;
            }

            $row->forceFill(['status' => $status])->save();
        }
    }

    private function usageStatusFromStripe(string $status, bool $paid): string
    {
        $status = strtolower(trim($status));

        if ($status === 'void')
        {
            return TeamUsageInvoice::STATUS_VOID;
        }

        if ($paid || $status === 'paid')
        {
            return TeamUsageInvoice::STATUS_PAID;
        }

        if ($status === 'uncollectible')
        {
            return TeamUsageInvoice::STATUS_UNCOLLECTIBLE;
        }

        if ($status === 'open')
        {
            return TeamUsageInvoice::STATUS_OPEN;
        }

        return TeamUsageInvoice::STATUS_DRAFT;
    }

    private function usageStatusFromLocalInvoice(int $status): string
    {
        return match ($status)
        {
            2 => TeamUsageInvoice::STATUS_PAID,
            3 => TeamUsageInvoice::STATUS_VOID,
            7 => TeamUsageInvoice::STATUS_UNCOLLECTIBLE,
            1 => TeamUsageInvoice::STATUS_OPEN,
            default => TeamUsageInvoice::STATUS_DRAFT,
        };
    }
}
