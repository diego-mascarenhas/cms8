<?php

namespace App\Services\Billing;

use App\Actions\Subscriptions\SyncStripeSubscriptions;
use App\Enums\TransactionType;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Payment;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\Team;
use App\Services\Stripe\TeamStripeSubscriptionServiceFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ClientServiceStatusSyncService
{
    public function __construct(
        private readonly TeamStripeSubscriptionServiceFactory $stripeFactory,
    ) {}

    public function refreshForPayment(Payment $payment): void
    {
        if ((int) $payment->status !== 2 || ! $payment->invoice_id)
        {
            return;
        }

        if ($payment->transaction_type !== TransactionType::INCOME)
        {
            return;
        }

        $invoice = Invoice::withoutGlobalScopes()->whereKey($payment->invoice_id)->first();
        if (! $invoice instanceof Invoice)
        {
            return;
        }

        $this->refreshForInvoice($invoice);
    }

    public function refreshForInvoice(Invoice $invoice): void
    {
        if ($invoice->operation !== 'sell' || ! $invoice->enterprise_id || ! $invoice->team_id)
        {
            return;
        }

        try
        {
            $this->refreshClientSubscriptions($invoice);
        } catch (Throwable $exception)
        {
            Log::warning('Client service status sync failed after payment', [
                'invoice_id' => $invoice->id,
                'enterprise_id' => $invoice->enterprise_id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function refreshClientSubscriptions(Invoice $invoice): void
    {
        $team = Team::query()->find($invoice->team_id);
        $enterprise = Enterprise::withoutGlobalScopes()->find($invoice->enterprise_id);
        if (! $team instanceof Team || ! $enterprise instanceof Enterprise)
        {
            return;
        }

        $stripe = $this->stripeFactory->make($team);
        if ($stripe === null)
        {
            return;
        }

        $subscriptions = $this->subscriptionsForClient($invoice, $enterprise);
        if ($subscriptions->isEmpty())
        {
            return;
        }

        $sync = new SyncStripeSubscriptions($stripe);

        foreach ($subscriptions as $subscription)
        {
            $stripeId = trim((string) $subscription->stripe_id);
            if ($stripeId === '' || ! str_starts_with($stripeId, 'sub_'))
            {
                continue;
            }

            try
            {
                $retrieved = $stripe->retrieve($stripeId);
                $sync->syncPayload($retrieved->toArray(), $team);
            } catch (Throwable $exception)
            {
                Log::warning('Stripe subscription refresh failed after payment', [
                    'invoice_id' => $invoice->id,
                    'subscription_id' => $subscription->id,
                    'stripe_id' => $stripeId,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return Collection<int, ServiceSync>
     */
    private function subscriptionsForClient(Invoice $invoice, Enterprise $enterprise): Collection
    {
        $linkedIds = Service::withoutGlobalScopes()
            ->where('enterprise_id', $enterprise->id)
            ->whereNotNull('subscription_id')
            ->pluck('subscription_id')
            ->filter()
            ->unique()
            ->values();

        $invoiceSubscriptionId = InvoiceSync::query()
            ->where('team_id', $invoice->team_id)
            ->where('provider', 'stripe')
            ->where('external_id', (string) $invoice->source_reference_id)
            ->orderByDesc('id')
            ->value('stripe_subscription_id');

        $customerId = trim((string) $enterprise->code);

        return ServiceSync::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('provider', 'stripe')
            ->where(function ($query)
            {
                $query->whereNull('type')->orWhere('type', 'sell');
            })
            ->where(function ($query) use ($customerId, $linkedIds, $invoiceSubscriptionId)
            {
                $matched = false;

                if (str_starts_with($customerId, 'cus_'))
                {
                    $query->where('customer_id', $customerId);
                    $matched = true;
                }

                if ($linkedIds->isNotEmpty())
                {
                    $method = $matched ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('id', $linkedIds->all());
                    $matched = true;
                }

                if (filled($invoiceSubscriptionId))
                {
                    $method = $matched ? 'orWhere' : 'where';
                    $query->{$method}('stripe_id', $invoiceSubscriptionId);
                    $matched = true;
                }

                if (! $matched)
                {
                    $query->whereRaw('1 = 0');
                }
            })
            ->orderBy('id')
            ->get();
    }
}
