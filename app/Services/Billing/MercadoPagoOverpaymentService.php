<?php

namespace App\Services\Billing;

use App\Enums\TransactionType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentSync;
use Illuminate\Support\Collection;

class MercadoPagoOverpaymentService
{
    private const TOLERANCE = 0.05;

    /** @var list<int> */
    private const BLOCKED_STATUSES = [2, 3, 4, 5, 6, 7, 9];

    /**
     * Keep on the invoice only what it can absorb. The rest stays unassigned, in observation.
     */
    public function holdExcessForObservation(Payment $payment): ?Payment
    {
        if (! $payment->invoice_id || (int) $payment->status === 0)
        {
            return null;
        }

        $invoice = Invoice::withoutGlobalScopes()->whereKey($payment->invoice_id)->first();
        if (! $invoice instanceof Invoice)
        {
            return null;
        }

        $room = $this->roomOnInvoice($invoice, (int) $payment->id);
        $amount = round((float) $payment->amount, 2);
        if ($amount - $room <= self::TOLERANCE)
        {
            return null;
        }

        $excess = round($amount - $room, 2);
        $payment->amount = $room;
        $payment->save();

        return $this->addObservationAmount($payment, $excess);
    }

    /**
     * After a partial registration, park whatever the operation still has left.
     */
    public function parkUnusedSyncRemainder(?PaymentSync $sync, Payment $source): ?Payment
    {
        if (! $sync instanceof PaymentSync)
        {
            return null;
        }

        $operation = $this->operationNumber((string) $source->source_reference_id);
        if ($operation === '')
        {
            return null;
        }

        $available = $this->syncMajorAmount($sync);
        $linked = $this->linkedAmount((int) $source->team_id, $operation);
        $observed = $this->observationAmount((int) $source->team_id, $operation);
        $missing = round($available - $linked - $observed, 2);

        if ($missing <= self::TOLERANCE)
        {
            return null;
        }

        return $this->addObservationAmount($source, $missing);
    }

    /**
     * Assign observation remainders of this invoice's operations to other unpaid invoices of the same client.
     *
     * @return Collection<int, Payment>
     */
    public function distributeObservationForInvoice(Invoice $invoice): Collection
    {
        $operations = Payment::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('invoice_id', $invoice->id)
            ->where('source_provider', 'mercadopago')
            ->where('status', '!=', 0)
            ->pluck('source_reference_id')
            ->map(fn ($reference) => $this->operationNumber((string) $reference))
            ->filter()
            ->unique()
            ->values();

        $created = collect();

        foreach ($operations as $operation)
        {
            $this->ensureObservationFromSync($invoice, (string) $operation);
            $created = $created->merge($this->distributeOperation((int) $invoice->team_id, (int) $invoice->enterprise_id, (string) $operation, $invoice->currency_id));
        }

        return $created->values();
    }

    /**
     * Reuse an observation remainder when the same operation is registered on another invoice.
     */
    public function consumeObservation(int $teamId, string $operation, Invoice $invoice, float $amount): ?Payment
    {
        $observation = $this->observationPayments($teamId, $operation)->first();
        if (! $observation instanceof Payment)
        {
            return null;
        }

        $available = round((float) $observation->amount, 2);
        $amount = round($amount, 2);

        if ($available - $amount > self::TOLERANCE)
        {
            $observation->amount = round($available - $amount, 2);
            $observation->save();

            return Payment::withoutGlobalScopes()->create([
                'team_id' => $observation->team_id,
                'enterprise_id' => $invoice->enterprise_id,
                'transaction_type' => $observation->transaction_type ?? TransactionType::INCOME,
                'date' => $observation->date,
                'invoice_id' => $invoice->id,
                'account_id' => $observation->account_id,
                'type_id' => $observation->type_id,
                'amount' => $amount,
                'remarks' => $observation->remarks,
                'status' => 2,
                'source_provider' => 'mercadopago',
                'source_reference_id' => $this->nextInvoiceReference($operation, (int) $invoice->id),
                'source_synced_at' => $observation->source_synced_at ?? now(),
            ]);
        }

        $observation->fill([
            'enterprise_id' => $invoice->enterprise_id,
            'invoice_id' => $invoice->id,
            'amount' => min($available, $amount),
            'source_reference_id' => $this->nextInvoiceReference($operation, (int) $invoice->id),
            'status' => 2,
        ]);
        $observation->save();

        return $observation->fresh();
    }

    /**
     * @return Collection<int, Payment>
     */
    public function observationsForInvoice(Invoice $invoice): Collection
    {
        $operations = Payment::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('invoice_id', $invoice->id)
            ->where('source_provider', 'mercadopago')
            ->pluck('source_reference_id')
            ->map(fn ($reference) => $this->operationNumber((string) $reference))
            ->filter()
            ->unique();

        if ($operations->isEmpty())
        {
            return collect();
        }

        return Payment::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('source_provider', 'mercadopago')
            ->whereNull('invoice_id')
            ->where('status', '!=', 0)
            ->where('amount', '>', 0)
            ->where(function ($query) use ($operations): void
            {
                foreach ($operations as $operation)
                {
                    $query->orWhere('source_reference_id', $operation.':observation')
                        ->orWhere('source_reference_id', 'like', $operation.':observation:%');
                }
            })
            ->orderBy('id')
            ->get();
    }

    public function operationNumber(string $reference): string
    {
        $reference = trim($reference);
        if ($reference === '')
        {
            return '';
        }

        return explode(':', $reference, 2)[0];
    }

    private function ensureObservationFromSync(Invoice $invoice, string $operation): void
    {
        $sync = PaymentSync::query()
            ->where('team_id', $invoice->team_id)
            ->where('provider', 'mercadopago')
            ->where('external_id', $operation)
            ->first();

        if (! $sync instanceof PaymentSync)
        {
            return;
        }

        $source = Payment::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('source_provider', 'mercadopago')
            ->where('invoice_id', $invoice->id)
            ->where(function ($query) use ($operation): void
            {
                $query->where('source_reference_id', $operation)
                    ->orWhere('source_reference_id', 'like', $operation.':%');
            })
            ->orderBy('id')
            ->first();

        if ($source instanceof Payment)
        {
            $this->parkUnusedSyncRemainder($sync, $source);
        }
    }

    /**
     * @return Collection<int, Payment>
     */
    private function distributeOperation(int $teamId, int $enterpriseId, string $operation, mixed $currencyId): Collection
    {
        $created = collect();
        $observations = $this->observationPayments($teamId, $operation);

        foreach ($observations as $observation)
        {
            $remaining = round((float) $observation->amount, 2);
            if ($remaining <= self::TOLERANCE)
            {
                continue;
            }

            $targets = Invoice::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('enterprise_id', $enterpriseId)
                ->where('operation', 'sell')
                ->where('balance', '>', 0)
                ->whereNotIn('status', self::BLOCKED_STATUSES)
                ->when($currencyId, fn ($query) => $query->where('currency_id', $currencyId))
                ->orderBy('date')
                ->orderBy('id')
                ->get();

            foreach ($targets as $target)
            {
                if ($remaining <= self::TOLERANCE)
                {
                    break;
                }

                $slice = round(min($remaining, (float) $target->balance), 2);
                if ($slice <= self::TOLERANCE)
                {
                    continue;
                }

                $assigned = $this->assignSlice($observation, $target, $operation, $slice);
                $created->push($assigned);
                $remaining = round($remaining - $slice, 2);
                $observation->refresh();
                if ($observation->invoice_id)
                {
                    break;
                }
            }

            $observation->refresh();
            if ($observation->invoice_id)
            {
                continue;
            }

            if ($remaining <= self::TOLERANCE)
            {
                $observation->amount = 0;
                $observation->status = 0;
                $observation->save();
            } else
            {
                $observation->amount = $remaining;
                $observation->save();
            }
        }

        return $created;
    }

    private function assignSlice(Payment $observation, Invoice $invoice, string $operation, float $slice): Payment
    {
        $observationAmount = round((float) $observation->amount, 2);

        if (abs($observationAmount - $slice) <= self::TOLERANCE)
        {
            $observation->fill([
                'enterprise_id' => $invoice->enterprise_id,
                'invoice_id' => $invoice->id,
                'amount' => $slice,
                'source_reference_id' => $this->nextInvoiceReference($operation, (int) $invoice->id),
                'status' => 2,
            ]);
            $observation->save();

            return $observation->fresh() ?? $observation;
        }

        $observation->amount = round($observationAmount - $slice, 2);
        $observation->save();

        return Payment::withoutGlobalScopes()->create([
            'team_id' => $observation->team_id,
            'enterprise_id' => $invoice->enterprise_id,
            'transaction_type' => $observation->transaction_type ?? TransactionType::INCOME,
            'date' => $observation->date,
            'invoice_id' => $invoice->id,
            'account_id' => $observation->account_id,
            'type_id' => $observation->type_id,
            'amount' => $slice,
            'remarks' => $observation->remarks,
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => $this->nextInvoiceReference($operation, (int) $invoice->id),
            'source_synced_at' => $observation->source_synced_at ?? now(),
        ]);
    }

    private function addObservationAmount(Payment $source, float $amount): Payment
    {
        $operation = $this->operationNumber((string) $source->source_reference_id);
        $existing = $this->observationPayments((int) $source->team_id, $operation)->first();

        if ($existing instanceof Payment)
        {
            $existing->amount = round((float) $existing->amount + $amount, 2);
            $existing->status = 2;
            $existing->save();

            return $existing->fresh() ?? $existing;
        }

        $remark = trim(__('invoice_payment.remainder_observation', ['operation' => $operation]));
        $remarks = filled($source->remarks) ? $remark."\n".$source->remarks : $remark;

        return Payment::withoutGlobalScopes()->create([
            'team_id' => $source->team_id,
            'enterprise_id' => $source->enterprise_id,
            'transaction_type' => $source->transaction_type ?? TransactionType::INCOME,
            'date' => $source->date,
            'invoice_id' => null,
            'account_id' => $source->account_id,
            'type_id' => $source->type_id,
            'amount' => round($amount, 2),
            'remarks' => $remarks,
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => $this->nextObservationReference($operation),
            'source_synced_at' => $source->source_synced_at ?? now(),
        ]);
    }

    private function roomOnInvoice(Invoice $invoice, int $paymentId): float
    {
        $others = (float) Payment::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('invoice_id', $invoice->id)
            ->where('status', '!=', 0)
            ->whereKeyNot($paymentId)
            ->sum('amount');

        return max(0, round((float) $invoice->total_amount - $others, 2));
    }

    private function linkedAmount(int $teamId, string $operation): float
    {
        return round((float) Payment::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('source_provider', 'mercadopago')
            ->where('status', '!=', 0)
            ->whereNotNull('invoice_id')
            ->where(function ($query) use ($operation): void
            {
                $query->where('source_reference_id', $operation)
                    ->orWhere('source_reference_id', 'like', $operation.':%');
            })
            ->sum('amount'), 2);
    }

    private function observationAmount(int $teamId, string $operation): float
    {
        return round((float) $this->observationPayments($teamId, $operation)->sum('amount'), 2);
    }

    /**
     * @return Collection<int, Payment>
     */
    private function observationPayments(int $teamId, string $operation): Collection
    {
        return Payment::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('source_provider', 'mercadopago')
            ->whereNull('invoice_id')
            ->where('status', '!=', 0)
            ->where('amount', '>', 0)
            ->where(function ($query) use ($operation): void
            {
                $query->where('source_reference_id', $operation.':observation')
                    ->orWhere('source_reference_id', 'like', $operation.':observation:%');
            })
            ->orderBy('id')
            ->get();
    }

    private function syncMajorAmount(PaymentSync $sync): float
    {
        $currency = strtoupper((string) $sync->currency);
        $cents = (int) $sync->amount_net_cents;

        if (in_array($currency, ['CLP', 'UYU', 'PYG'], true))
        {
            return (float) $cents;
        }

        return round($cents / 100, 2);
    }

    private function nextObservationReference(string $operation): string
    {
        $candidate = $operation.':observation';
        $suffix = 2;

        while ($this->referenceTaken($candidate))
        {
            $candidate = $operation.':observation:'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function nextInvoiceReference(string $operation, int $invoiceId): string
    {
        $taken = $this->referenceTaken($operation);
        if (! $taken)
        {
            return $operation;
        }

        $candidate = $operation.':'.$invoiceId;
        $suffix = 2;

        while ($this->referenceTaken($candidate))
        {
            $candidate = $operation.':'.$invoiceId.':'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function referenceTaken(string $reference): bool
    {
        return Payment::withoutGlobalScopes()
            ->where('source_provider', 'mercadopago')
            ->where('source_reference_id', $reference)
            ->exists();
    }
}
