<?php

namespace App\Services\Finance;

use App\Enums\TransactionType;
use App\Models\BankStatementLine;
use App\Models\Enterprise;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentSync;
use App\Support\SearchNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class BankStatementInvoiceCandidateService
{
    /**
     * Rank open invoices for a statement line: enterprise/alias match, then amount, then date.
     * Cross-currency amounts are converted. An inexact amount is interpreted, not preselected.
     *
     * @return array{
     *     operation: string,
     *     amount: float,
     *     suggested_invoice_id: int|null,
     *     suggested_invoice_number: string|null,
     *     suggested_remarks: string|null,
     *     amount_exact: bool,
     *     preselect_invoice: bool,
     *     interpretation: string|null,
     *     invoices: list<array<string, mixed>>
     * }
     */
    public function candidatesForLine(BankStatementLine $line, int $teamId, string $search = ''): array
    {
        $isExpense = (float) $line->amount < 0;
        $operation = $isExpense ? 'buy' : 'sell';
        $amount = abs(round((float) $line->amount, 2));
        $lineCurrency = strtoupper((string) ($line->currency ?: ''));
        $lineText = trim(implode(' ', array_values(array_unique(array_filter([
            trim((string) ($line->reference ?? '')),
            trim((string) ($line->description ?? '')),
            trim((string) ($line->payer_name ?? '')),
        ], static fn (string $part): bool => $part !== '')))));
        $lineHaystack = SearchNormalizer::normalize($lineText);
        $lineDate = $line->occurred_at ? Carbon::parse($line->occurred_at)->startOfDay() : null;

        $query = Invoice::query()
            ->with(['enterprise:id,name,data', 'currency:id,code'])
            ->where('team_id', $teamId)
            ->where('operation', $operation)
            ->where('balance', '>', 0)
            ->orderByDesc('date')
            ->orderByDesc('id');

        $search = trim($search);

        if ($search !== '')
        {
            $query->where(function ($builder) use ($search): void
            {
                SearchNormalizer::applyColumnsNavbarConditions($builder, ['number'], $search);
                $builder->orWhereHas('enterprise', function ($enterpriseQuery) use ($search): void
                {
                    SearchNormalizer::applyColumnsNavbarConditions($enterpriseQuery, ['name'], $search);
                });
            });
        }

        /** @var Collection<int, Invoice> $invoices */
        $invoices = $query
            ->limit(80)
            ->get(['id', 'number', 'date', 'total_amount', 'balance', 'currency_id', 'enterprise_id', 'operation', 'source_provider', 'source_reference_id']);

        $providerInvoices = $search === ''
            ? $this->providerInvoices($teamId, $operation, $amount, $lineCurrency, $lineDate, $lineHaystack)
            : collect();

        $invoices = $invoices
            ->concat($providerInvoices)
            ->unique(fn (Invoice $invoice): int => (int) $invoice->id)
            ->values();

        $ranked = $invoices
            ->map(function (Invoice $invoice) use ($lineHaystack, $amount, $lineCurrency, $lineDate, $providerInvoices): array
            {
                $enterprise = $invoice->enterprise;
                $enterpriseScore = $this->enterpriseMatchScore($enterprise, $lineHaystack);
                $invoiceCurrency = strtoupper((string) ($invoice->currency?->code ?? ''));
                $balance = round((float) $invoice->balance, 2);
                $total = round((float) $invoice->total_amount, 2);
                $convertedBalance = $this->amountInLineCurrency($balance, $invoiceCurrency, $lineCurrency, $lineDate);
                $convertedTotal = $this->amountInLineCurrency($total, $invoiceCurrency, $lineCurrency, $lineDate);
                $fxApplied = $invoiceCurrency !== '' && $lineCurrency !== '' && $invoiceCurrency !== $lineCurrency;
                $comparable = $convertedBalance ?? ($fxApplied ? null : $balance);
                $comparableTotal = $convertedTotal ?? ($fxApplied ? null : $total);
                $amountDelta = $comparable === null
                    ? 9999.0
                    : min(abs($comparable - $amount), abs(($comparableTotal ?? $comparable) - $amount));
                $amountExact = $this->isExactAmount($amount, $comparable, $fxApplied);
                $amountScore = $amountExact ? 50 : max(0, 50 - min(50, (int) round($amountDelta)));

                $date = filled($invoice->date) ? Carbon::parse($invoice->date)->startOfDay() : null;
                $days = ($date && $lineDate) ? abs($date->diffInDays($lineDate)) : 999;
                $dateScore = $days === 999 ? 0 : max(0, 30 - min(30, (int) $days));
                $providerHit = $providerInvoices->contains(fn (Invoice $candidate): bool => (int) $candidate->id === (int) $invoice->id);
                $score = ($enterpriseScore * 1000) + ($providerHit ? 800 : 0) + ($amountScore * 10) + $dateScore;

                return [
                    'invoice' => $invoice,
                    'enterprise_score' => $enterpriseScore,
                    'amount_score' => $amountScore,
                    'date_score' => $dateScore,
                    'score' => $score,
                    'amount_exact' => $amountExact,
                    'converted_balance' => $comparable,
                    'fx_applied' => $fxApplied && $comparable !== null,
                    'provider_hit' => $providerHit,
                    'days' => $days,
                ];
            })
            ->sort(function (array $left, array $right): int
            {
                return $right['score'] <=> $left['score']
                    ?: $right['enterprise_score'] <=> $left['enterprise_score']
                    ?: ($right['amount_exact'] <=> $left['amount_exact'])
                    ?: $right['amount_score'] <=> $left['amount_score']
                    ?: $right['date_score'] <=> $left['date_score'];
            })
            ->values()
            ->take(20);

        $history = $search === ''
            ? $this->historicalPaymentHint($teamId, $operation, $amount, $lineCurrency, $lineDate, $ranked)
            : null;

        $rows = $ranked->map(function (array $row): array
        {
            /** @var Invoice $invoice */
            $invoice = $row['invoice'];
            $date = $invoice->date;

            return [
                'id' => (int) $invoice->id,
                'number' => (string) $invoice->number,
                'date' => filled($date) ? Carbon::parse($date)->format('Y-m-d') : null,
                'enterprise_name' => (string) ($invoice->enterprise?->name ?? ''),
                'total_amount' => round((float) $invoice->total_amount, 2),
                'balance' => round((float) $invoice->balance, 2),
                'converted_balance' => $row['converted_balance'],
                'currency_code' => strtoupper((string) ($invoice->currency?->code ?? '')),
                'operation' => (string) $invoice->operation,
                'match_score' => (int) $row['score'],
                'matched_by_enterprise' => (int) $row['enterprise_score'] > 0,
                'amount_exact' => (bool) $row['amount_exact'],
            ];
        })->all();

        $top = $ranked->first();
        $suggestedId = null;
        $suggestedNumber = null;
        $suggestedRemarks = $lineText !== '' ? $lineText : null;
        $amountExact = false;
        $basis = null;

        if (is_array($top) && ((int) $top['enterprise_score'] > 0 || $top['provider_hit'] === true))
        {
            /** @var Invoice $suggestedInvoice */
            $suggestedInvoice = $top['invoice'];
            $suggestedId = (int) $suggestedInvoice->id;
            $suggestedNumber = (string) $suggestedInvoice->number;
            $amountExact = (bool) $top['amount_exact'];
            $basis = $top['provider_hit'] === true ? 'provider' : 'enterprise';
            $enterpriseRemarks = $suggestedInvoice->enterprise?->bankRemarks();

            if (filled($enterpriseRemarks))
            {
                $suggestedRemarks = $enterpriseRemarks;
            }
        } elseif (is_array($top) && (int) $top['amount_score'] >= 45 && (int) $top['date_score'] >= 20)
        {
            $suggestedId = (int) $top['invoice']->id;
            $suggestedNumber = (string) $top['invoice']->number;
            $amountExact = (bool) $top['amount_exact'];
            $basis = 'date';
        } elseif (is_array($history) && $history['invoice_id'] !== null)
        {
            $suggestedId = (int) $history['invoice_id'];
            $suggestedNumber = $history['invoice_number'];
            $amountExact = false;
            $basis = 'history';
        }

        if (is_array($history) && $basis !== 'provider')
        {
            $basis = $basis === null ? 'history' : $basis;
        }

        return [
            'operation' => $operation,
            'amount' => $amount,
            'suggested_invoice_id' => $suggestedId,
            'suggested_invoice_number' => $suggestedNumber,
            'suggested_remarks' => $suggestedRemarks,
            'amount_exact' => $suggestedId !== null && $amountExact,
            'preselect_invoice' => $suggestedId !== null && $amountExact,
            'interpretation' => $this->interpretation(
                $top,
                $history,
                $suggestedId,
                $suggestedNumber,
                $amountExact,
                $basis,
                $amount,
                $lineCurrency,
            ),
            'invoices' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $top
     * @param  array{enterprise_name: string, paid_at: string, amount: float, invoice_id: int|null, invoice_number: string|null}|null  $history
     */
    private function interpretation(
        ?array $top,
        ?array $history,
        ?int $suggestedId,
        ?string $suggestedNumber,
        bool $amountExact,
        ?string $basis,
        float $lineAmount,
        string $lineCurrency,
    ): ?string {
        if ($suggestedId === null && $history === null)
        {
            return null;
        }

        /** @var Invoice|null $invoice */
        $invoice = is_array($top) ? $top['invoice'] : null;
        $enterpriseName = (string) ($invoice?->enterprise?->name ?: ($history['enterprise_name'] ?? ''));
        $invoiceLabel = $suggestedNumber ?: ($history['invoice_number'] ?? null);
        $converted = is_array($top) ? $top['converted_balance'] : null;
        $invoiceAmount = $converted !== null
            ? number_format((float) $converted, 2, ',', '.').' '.$lineCurrency
            : null;
        $lineAmountLabel = number_format($lineAmount, 2, ',', '.').($lineCurrency !== '' ? ' '.$lineCurrency : '');

        if ($basis === 'provider' && $invoice instanceof Invoice)
        {
            $provider = $invoice->source_provider === 'mercadopago' ? 'Mercado Pago' : 'Stripe';

            if ($amountExact)
            {
                return __('Coincide con un cobro de :provider de :enterprise, factura :number.', [
                    'provider' => $provider,
                    'enterprise' => $enterpriseName !== '' ? $enterpriseName : __('el cliente'),
                    'number' => (string) $invoiceLabel,
                ]);
            }

            return __('Interpreto un cobro de :provider para :enterprise. La factura :number no coincide en importe (:line vs :invoice). Asignala a mano.', [
                'provider' => $provider,
                'enterprise' => $enterpriseName !== '' ? $enterpriseName : __('el cliente'),
                'number' => (string) $invoiceLabel,
                'line' => $lineAmountLabel,
                'invoice' => $invoiceAmount ?: __('sin conversión'),
            ]);
        }

        if ($history !== null && ! $amountExact)
        {
            $historyText = __('Interpreto :enterprise porque ya hubo un cobro similar el :date (:amount).', [
                'enterprise' => $history['enterprise_name'],
                'date' => Carbon::parse($history['paid_at'])->format('d/m/Y'),
                'amount' => number_format((float) $history['amount'], 2, ',', '.').($lineCurrency !== '' ? ' '.$lineCurrency : ''),
            ]);

            if ($invoiceLabel === null)
            {
                return $historyText.' '.__('No hay una factura abierta con el mismo importe.');
            }

            return $historyText.' '.__('La factura :number no coincide en importe (:line vs :invoice). Asignala a mano.', [
                'number' => $invoiceLabel,
                'line' => $lineAmountLabel,
                'invoice' => $invoiceAmount ?: number_format((float) ($invoice?->balance ?? 0), 2, ',', '.'),
            ]);
        }

        if ($enterpriseName === '' || $invoiceLabel === null)
        {
            return null;
        }

        if ($amountExact)
        {
            return __('Coincide con :enterprise, factura :number e importe.', [
                'enterprise' => $enterpriseName,
                'number' => $invoiceLabel,
            ]);
        }

        $why = $basis === 'date'
            ? __('la fecha es cercana')
            : __('el nombre del movimiento');

        return __('Interpreto :enterprise por :why. La factura :number no coincide en importe (:line vs :invoice). Asignala a mano.', [
            'enterprise' => $enterpriseName,
            'why' => $why,
            'number' => $invoiceLabel,
            'line' => $lineAmountLabel,
            'invoice' => $invoiceAmount ?: number_format((float) ($invoice?->balance ?? 0), 2, ',', '.'),
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $ranked
     * @return array{enterprise_name: string, paid_at: string, amount: float, invoice_id: int|null, invoice_number: string|null}|null
     */
    private function historicalPaymentHint(
        int $teamId,
        string $operation,
        float $lineAmount,
        string $lineCurrency,
        ?Carbon $lineDate,
        Collection $ranked,
    ): ?array {
        $enterpriseIds = $ranked
            ->filter(fn (array $row): bool => (int) $row['enterprise_score'] > 0)
            ->map(fn (array $row): int => (int) $row['invoice']->enterprise_id)
            ->filter()
            ->unique()
            ->values();

        if ($enterpriseIds->isEmpty())
        {
            return null;
        }

        $transactionType = $operation === 'buy' ? TransactionType::EXPENSE : TransactionType::INCOME;
        $payments = Payment::withoutGlobalScopes()
            ->with(['enterprise:id,name', 'invoice:id,number,currency_id', 'invoice.currency:id,code', 'account.currency:id,code'])
            ->where('team_id', $teamId)
            ->where('transaction_type', $transactionType->value)
            ->whereIn('enterprise_id', $enterpriseIds->all())
            ->orderByDesc('date')
            ->limit(20)
            ->get();

        foreach ($payments as $payment)
        {
            $paymentCurrency = strtoupper((string) ($payment->account?->currency?->code ?: $payment->invoice?->currency?->code ?: $lineCurrency));
            $paymentAmount = round((float) $payment->amount, 2);
            $converted = $this->amountInLineCurrency($paymentAmount, $paymentCurrency, $lineCurrency, $lineDate);
            $fxApplied = $paymentCurrency !== '' && $lineCurrency !== '' && $paymentCurrency !== $lineCurrency;

            if (! $this->isExactAmount($lineAmount, $converted ?? ($fxApplied ? null : $paymentAmount), $fxApplied))
            {
                continue;
            }

            $openInvoice = $ranked->first(function (array $row) use ($payment): bool
            {
                return (int) $row['invoice']->enterprise_id === (int) $payment->enterprise_id
                    && (bool) $row['amount_exact'] === false;
            });

            return [
                'enterprise_name' => (string) ($payment->enterprise?->name ?? ''),
                'paid_at' => Carbon::parse($payment->date)->toDateString(),
                'amount' => (float) ($converted ?? $paymentAmount),
                'invoice_id' => is_array($openInvoice) ? (int) $openInvoice['invoice']->id : null,
                'invoice_number' => is_array($openInvoice) ? (string) $openInvoice['invoice']->number : null,
            ];
        }

        return null;
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function providerInvoices(
        int $teamId,
        string $operation,
        float $lineAmount,
        string $lineCurrency,
        ?Carbon $lineDate,
        string $lineHaystack,
    ): Collection {
        if ($lineDate === null || $operation !== 'sell')
        {
            return collect();
        }

        $syncs = PaymentSync::query()
            ->where('team_id', $teamId)
            ->whereIn('provider', ['stripe', 'mercadopago'])
            ->whereBetween('charge_created_at', [
                $lineDate->copy()->subDays(14),
                $lineDate->copy()->addDays(14)->endOfDay(),
            ])
            ->orderByDesc('charge_created_at')
            ->limit(40)
            ->get();

        $externalIds = [];

        foreach ($syncs as $sync)
        {
            $syncAmount = $this->syncAmount($sync);
            $syncCurrency = strtoupper((string) $sync->currency);
            $converted = $this->amountInLineCurrency($syncAmount, $syncCurrency, $lineCurrency, $lineDate);
            $fxApplied = $syncCurrency !== '' && $lineCurrency !== '' && $syncCurrency !== $lineCurrency;
            $payer = SearchNormalizer::normalize((string) ($sync->settlementPayerName() ?: $sync->description));
            $nameHit = $payer !== '' && $lineHaystack !== '' && (str_contains($lineHaystack, $payer) || str_contains($payer, $lineHaystack));

            if (! $nameHit && ! $this->isExactAmount($lineAmount, $converted, $fxApplied))
            {
                continue;
            }

            $externalId = trim((string) $sync->invoice_external_id);
            if ($externalId !== '')
            {
                $externalIds[] = $externalId;
            }
        }

        if ($externalIds === [])
        {
            return collect();
        }

        return Invoice::query()
            ->with(['enterprise:id,name,data', 'currency:id,code'])
            ->where('team_id', $teamId)
            ->where('operation', 'sell')
            ->where('balance', '>', 0)
            ->whereIn('source_reference_id', array_values(array_unique($externalIds)))
            ->get(['id', 'number', 'date', 'total_amount', 'balance', 'currency_id', 'enterprise_id', 'operation', 'source_provider', 'source_reference_id']);
    }

    private function syncAmount(PaymentSync $sync): float
    {
        $currency = strtoupper((string) $sync->currency);
        $cents = (int) $sync->amount_net_cents;

        return in_array($currency, ['CLP', 'UYU', 'PYG'], true)
            ? (float) $cents
            : round($cents / 100, 2);
    }

    private function amountInLineCurrency(float $amount, string $from, string $lineCurrency, ?Carbon $date): ?float
    {
        $from = strtoupper(trim($from));
        $lineCurrency = strtoupper(trim($lineCurrency));

        if ($from === '' || $lineCurrency === '')
        {
            return null;
        }

        if ($from === $lineCurrency)
        {
            return round($amount, 2);
        }

        if ($date !== null)
        {
            $converted = ExchangeRate::convertOnOrBeforeDate($amount, $from, $lineCurrency, $date);

            if ($converted !== null)
            {
                return $converted;
            }
        }

        return ExchangeRate::convert($amount, $from, $lineCurrency);
    }

    private function isExactAmount(float $lineAmount, ?float $converted, bool $convertedFx): bool
    {
        if ($converted === null)
        {
            return false;
        }

        $delta = abs($converted - $lineAmount);

        if (! $convertedFx)
        {
            return $delta <= 0.05;
        }

        return $delta <= max(0.5, $lineAmount * 0.01);
    }

    private function enterpriseMatchScore(?Enterprise $enterprise, string $lineHaystack): int
    {
        if (! $enterprise || $lineHaystack === '')
        {
            return 0;
        }

        $score = 0;

        foreach ($enterprise->bankAliases() as $alias)
        {
            $normalizedAlias = SearchNormalizer::normalize($alias);

            if ($normalizedAlias !== '' && str_contains($lineHaystack, $normalizedAlias))
            {
                $score = max($score, mb_strlen($normalizedAlias) >= 6 ? 5 : 3);
            }
        }

        $name = SearchNormalizer::normalize((string) $enterprise->name);

        if ($name !== '' && str_contains($lineHaystack, $name))
        {
            $score = max($score, 4);
        }

        foreach (SearchNormalizer::significantTokens((string) $enterprise->name) as $token)
        {
            if (mb_strlen($token) < 4)
            {
                continue;
            }

            if (str_contains($lineHaystack, $token))
            {
                $score = max($score, 2);
            }
        }

        return $score;
    }
}
