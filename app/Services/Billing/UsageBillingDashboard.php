<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Services\TeamBillingUsageSummaryService;
use App\Support\DemoTeam;
use App\Support\TeamUsageInvoiceFrequency;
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
        private readonly TeamUsageInvoiceDraftIssuer $issuer,
    ) {}

    /** @return array<string, mixed> */
    public function summary(bool $businessOnly): array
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
        $rows = collect();
        $now = now();
        foreach ($teams->get() as $team)
        {
            $frequency = TeamUsageInvoiceFrequency::for($team);
            [$from, $closes] = TeamUsageInvoiceFrequency::window($team, $frequency, $now, false);
            $windows = $this->issuer->dueJobs($team, $now, false);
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

        return $rows->sortBy('period_to');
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
