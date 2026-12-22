<?php

namespace App\Services\Billing;

use App\Helpers\Helpers;
use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Services\StripeAccountResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Stripe\Customer;
use Stripe\Invoice;
use Stripe\Stripe;
use Throwable;

class TeamSaasInvoiceHistoryService
{
    /**
     * Invoices billed to this team's Stripe customer.
     *
     * Prefers the live Stripe list. When Stripe cannot be reached, falls back to
     * synced rows for the same customer so the team owner still sees their invoices.
     *
     * @return Collection<int, object{
     *     id: string,
     *     number: string,
     *     created_at: \Carbon\CarbonInterface|null,
     *     amount_cents: int,
     *     currency: string,
     *     amount_label: string,
     *     status: string,
     *     invoice_pdf: string|null,
     *     hosted_invoice_url: string|null
     * }>
     */
    public function forTeam(Team $team): Collection
    {
        $customerId = trim((string) ($team->stripe_id ?? ''));
        if ($customerId === '' || ! str_starts_with($customerId, 'cus_'))
        {
            return $this->mergeUsageInvoices($team, collect());
        }

        try
        {
            Stripe::setApiKey(StripeAccountResolver::secretForCategory('mailer'));
            $customer = Customer::retrieve($customerId);
            $customerTeamId = $customer->metadata->team_id ?? null;
            if ($customerTeamId && (int) $customerTeamId !== (int) $team->id)
            {
                Log::warning('Customer stripe_id does not match team in TeamSaasInvoiceHistoryService', [
                    'team_id' => $team->id,
                    'customer_team_id' => $customerTeamId,
                    'stripe_customer_id' => $customerId,
                ]);

                return $this->mergeUsageInvoices($team, collect());
            }

            $invoices = Invoice::all([
                'customer' => $customerId,
                'limit' => 20,
            ]);

            return $this->mergeUsageInvoices(
                $team,
                collect($invoices->data)
                    ->map(fn ($invoice): object => $this->fromStripeInvoice($invoice))
                    ->values(),
            );
        } catch (Throwable $exception)
        {
            Log::warning('Falling back to local invoice history for team billing', [
                'team_id' => $team->id,
                'stripe_id' => $customerId,
                'message' => $exception->getMessage(),
            ]);

            return $this->mergeUsageInvoices($team, $this->fromLocalSyncs($customerId));
        }
    }

    /**
     * @param  Collection<int, object>  $invoices
     * @return Collection<int, object>
     */
    private function mergeUsageInvoices(Team $team, Collection $invoices): Collection
    {
        $knownIds = $invoices->pluck('id')->filter()->all();

        $usageInvoices = TeamUsageInvoice::query()
            ->where('team_id', $team->id)
            ->whereNotNull('stripe_invoice_id')
            ->where('stripe_invoice_id', '!=', '')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reject(fn (TeamUsageInvoice $invoice): bool => in_array((string) $invoice->stripe_invoice_id, $knownIds, true))
            ->map(fn (TeamUsageInvoice $invoice): object => $this->fromUsageInvoice($invoice));

        return $invoices
            ->concat($usageInvoices)
            ->sortByDesc(fn (object $invoice) => $invoice->created_at?->timestamp ?? 0)
            ->values()
            ->take(20);
    }

    /**
     * @return Collection<int, object>
     */
    private function fromLocalSyncs(string $customerId): Collection
    {
        return InvoiceSync::query()
            ->where('provider', 'stripe')
            ->where('customer_id', $customerId)
            ->orderByDesc('invoice_created_at')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->unique('external_id')
            ->take(20)
            ->map(fn (InvoiceSync $sync): object => $this->fromInvoiceSync($sync))
            ->values();
    }

    private function fromStripeInvoice(object $invoice): object
    {
        $amountCents = (int) ($invoice->amount_due ?? 0);
        $currency = strtoupper((string) ($invoice->currency ?? 'eur'));

        return (object) [
            'id' => (string) ($invoice->id ?? ''),
            'number' => filled($invoice->number ?? null) ? (string) $invoice->number : 'N/A',
            'created_at' => isset($invoice->created) ? Carbon::createFromTimestamp((int) $invoice->created) : null,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'amount_label' => Helpers::formatMoneyFromCents($amountCents, $currency),
            'status' => (string) ($invoice->status ?? ''),
            'invoice_pdf' => filled($invoice->invoice_pdf ?? null) ? (string) $invoice->invoice_pdf : null,
            'hosted_invoice_url' => filled($invoice->hosted_invoice_url ?? null) ? (string) $invoice->hosted_invoice_url : null,
        ];
    }

    private function fromUsageInvoice(TeamUsageInvoice $invoice): object
    {
        $sync = InvoiceSync::query()
            ->where('provider', 'stripe')
            ->where('external_id', $invoice->stripe_invoice_id)
            ->orderByDesc('id')
            ->first();

        if ($sync instanceof InvoiceSync)
        {
            return $this->fromInvoiceSync($sync);
        }

        $amountCents = (int) $invoice->billed_cents;
        $currency = strtoupper((string) ($invoice->currency ?: 'usd'));
        $period = $invoice->period_from?->format('d/m/Y');

        return (object) [
            'id' => (string) $invoice->stripe_invoice_id,
            'number' => $period ? 'Consumo '.$period : 'Consumo',
            'created_at' => $invoice->issued_at ?? $invoice->period_to,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'amount_label' => Helpers::formatMoneyFromCents($amountCents, $currency),
            'status' => (string) $invoice->status,
            'invoice_pdf' => null,
            'hosted_invoice_url' => null,
        ];
    }

    private function fromInvoiceSync(InvoiceSync $sync): object
    {
        $amountCents = (int) round(((float) ($sync->amount_due ?? $sync->total ?? 0)) * 100);
        $currency = strtoupper((string) ($sync->currency ?: 'eur'));
        $pdf = trim((string) ($sync->invoice_pdf ?? ''));
        $hosted = trim((string) ($sync->hosted_invoice_url ?? ''));

        return (object) [
            'id' => (string) $sync->external_id,
            'number' => filled($sync->number) ? (string) $sync->number : 'N/A',
            'created_at' => $sync->invoice_created_at,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'amount_label' => Helpers::formatMoneyFromCents($amountCents, $currency),
            'status' => (string) ($sync->status ?? ''),
            'invoice_pdf' => $pdf !== '' ? $pdf : null,
            'hosted_invoice_url' => $hosted !== '' ? $hosted : null,
        ];
    }
}
