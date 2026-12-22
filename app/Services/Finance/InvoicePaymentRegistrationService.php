<?php

namespace App\Services\Finance;

use App\Enums\TransactionType;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentSync;
use App\Models\PaymentType;
use App\Models\User;
use App\Services\Billing\ClientServiceStatusSyncService;
use App\Services\Billing\MercadoPagoOverpaymentService;
use App\Services\Billing\StripeInvoiceOutOfBandPaymentService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class InvoicePaymentRegistrationService
{
    /** @var list<int> */
    private const BLOCKED_STATUSES = [3, 4, 5, 6, 7, 9];

    private const CASH_PAYMENT_TYPE_ID = 1;

    private const MERCADOPAGO_PAYMENT_TYPE_ID = 12;

    /** @var list<int> */
    private const TRANSFER_PAYMENT_TYPE_IDS = [2, 3, 9, 11];

    public function __construct(
        private readonly InvoiceCurrencyService $invoiceCurrencyService,
        private readonly StripeInvoiceOutOfBandPaymentService $stripeOutOfBandPaymentService,
        private readonly MercadoPagoOverpaymentService $mercadoPagoOverpaymentService,
        private readonly ClientServiceStatusSyncService $clientServiceStatusSyncService,
    ) {}

    public function canRegisterPayment(User $user, Invoice $invoice): bool
    {
        if (! $user->currentTeam || (int) $invoice->team_id !== (int) $user->currentTeam->id)
        {
            return false;
        }

        if (! $user->canManageTeam($user->currentTeam))
        {
            return false;
        }

        return $this->isPaymentRegistrationEligible($invoice);
    }

    public function isPaymentRegistrationEligible(Invoice $invoice): bool
    {
        if ($invoice->isFullyCreditedOriginal() || $invoice->collectionBalance() <= 0)
        {
            return false;
        }

        if (in_array((int) $invoice->status, self::BLOCKED_STATUSES, true))
        {
            return false;
        }

        if ($this->isStripeInvoiceCollected($invoice))
        {
            return false;
        }

        return $this->manualAccountsForInvoiceCurrency($invoice)->isNotEmpty();
    }

    public function isStripeInvoiceCollected(Invoice $invoice): bool
    {
        if (! filled($invoice->source_reference_id) || ! str_starts_with((string) $invoice->source_reference_id, 'in_'))
        {
            return false;
        }

        $sync = $invoice->relationLoaded('stripeInvoiceSync')
            ? $invoice->stripeInvoiceSync
            : $invoice->stripeInvoiceSync()->first();

        if (! $sync instanceof InvoiceSync)
        {
            return false;
        }

        if ($sync->paid)
        {
            return true;
        }

        return strtolower((string) $sync->status) === 'paid';
    }

    /**
     * @return array{
     *     amount: float,
     *     date: string,
     *     account_id: int|null,
     *     type_id: int,
     *     accounts: array<int, array{id: int, name: string, payment_type_ids: list<int>, is_mercadopago: bool}>,
     *     payment_types: array<int, array{id: int, name: string}>,
     *     currency_code: string,
     *     mercadopago_account_ids: list<int>
     * }
     */
    public function formDefaults(Invoice $invoice, bool $includeMercadoPago = false): array
    {
        $accounts = $this->manualAccountsForInvoiceCurrency($invoice);

        if ($includeMercadoPago)
        {
            $mpAccounts = $this->accountsForInvoiceCurrency($invoice)
                ->filter(fn (PaymentAccount $account): bool => $this->isMercadoPagoAccount($account));

            // MP account may have null currency_id (auto-created); still offer it.
            if ($mpAccounts->isEmpty())
            {
                $mpAccounts = PaymentAccount::withoutGlobalScopes()
                    ->where('team_id', $invoice->team_id)
                    ->where('status', 1)
                    ->get()
                    ->filter(fn (PaymentAccount $account): bool => $this->isMercadoPagoAccount($account));
            }

            foreach ($mpAccounts as $mpAccount)
            {
                if (! $accounts->contains(fn (PaymentAccount $existing): bool => (int) $existing->id === (int) $mpAccount->id))
                {
                    $accounts->push($mpAccount);
                }
            }

            $accounts = $accounts->sortBy('name')->values();
        }

        $preferredAccount = null;

        if ($includeMercadoPago)
        {
            $preferredAccount = $accounts->first(fn (PaymentAccount $account): bool => $this->isMercadoPagoAccount($account));
        }

        if ($preferredAccount === null)
        {
            $preferredAccount = $accounts->first(function (PaymentAccount $account): bool
            {
                if ($this->isMercadoPagoAccount($account))
                {
                    return false;
                }

                $name = mb_strtolower((string) $account->name);

                return str_contains($name, 'efectivo') || preg_match('/\bcash\b/u', $name) === 1;
            }) ?? $accounts->first(fn (PaymentAccount $account): bool => ! $this->isMercadoPagoAccount($account))
                ?? $accounts->first();
        }

        $typeIdsByAccount = [];
        foreach ($accounts as $account)
        {
            $typeIdsByAccount[(int) $account->id] = $this->invoiceFormPaymentTypeIds($account);
        }

        $paymentTypeIds = collect($typeIdsByAccount)
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $paymentTypes = PaymentType::query()
            ->whereIn('id', $paymentTypeIds === [] ? [self::CASH_PAYMENT_TYPE_ID] : $paymentTypeIds)
            ->get(['id', 'name'])
            ->sortBy('id')
            ->map(fn ($type) => ['id' => $type->id, 'name' => $type->display_name])
            ->values()
            ->all();

        $mappedAccounts = $accounts
            ->map(fn (PaymentAccount $account) => [
                'id' => $account->id,
                'name' => $account->name,
                'payment_type_ids' => $typeIdsByAccount[(int) $account->id] ?? [],
                'is_mercadopago' => $this->isMercadoPagoAccount($account),
            ])
            ->values()
            ->all();

        $preferredTypeIds = $preferredAccount
            ? ($typeIdsByAccount[(int) $preferredAccount->id] ?? [])
            : [];

        return [
            'amount' => round((float) $invoice->balance, 2),
            'date' => now()->toDateString(),
            'account_id' => $preferredAccount?->id,
            'type_id' => ($preferredAccount && $this->isMercadoPagoAccount($preferredAccount) && in_array(self::MERCADOPAGO_PAYMENT_TYPE_ID, $preferredTypeIds, true))
                ? self::MERCADOPAGO_PAYMENT_TYPE_ID
                : ($preferredTypeIds[0] ?? self::CASH_PAYMENT_TYPE_ID),
            'accounts' => $mappedAccounts,
            'payment_types' => $paymentTypes,
            'currency_code' => $invoice->currency_code,
            'mercadopago_account_ids' => collect($mappedAccounts)
                ->filter(fn (array $account): bool => $account['is_mercadopago'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
        ];
    }

    public function isMercadoPagoAccount(PaymentAccount $account): bool
    {
        $code = mb_strtoupper(trim((string) $account->code));
        $name = mb_strtolower((string) $account->name);

        if ($code === 'MP' || str_contains($code, 'MERCADOPAGO') || str_contains($code, 'MERCADO_PAGO'))
        {
            return true;
        }

        return str_contains($name, 'mercado pago') || str_contains($name, 'mercadopago');
    }

    /**
     * @return Collection<int, PaymentAccount>
     */
    public function accountsForInvoiceCurrency(Invoice $invoice): Collection
    {
        $currencyId = $invoice->currency_id ?? $this->invoiceCurrencyService->defaultCurrencyId();

        return PaymentAccount::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('status', 1)
            ->where('currency_id', $currencyId)
            ->orderBy('name')
            ->get();
    }

    /**
     * Cash drawers and accounts that can receive a transfer.
     *
     * @return Collection<int, PaymentAccount>
     */
    public function manualAccountsForInvoiceCurrency(Invoice $invoice): Collection
    {
        return $this->accountsForInvoiceCurrency($invoice)
            ->filter(fn (PaymentAccount $account): bool => $this->manualPaymentTypeIds($account) !== [])
            ->values();
    }

    /**
     * @return list<int>
     */
    public function manualPaymentTypeIds(PaymentAccount $account): array
    {
        $accepted = $this->acceptedTypeIds($account);

        return array_values(array_filter(
            $accepted,
            fn (int $id): bool => $id === self::CASH_PAYMENT_TYPE_ID
                || in_array($id, self::TRANSFER_PAYMENT_TYPE_IDS, true),
        ));
    }

    /**
     * @return list<int>
     */
    public function invoiceFormPaymentTypeIds(PaymentAccount $account): array
    {
        $ids = $this->manualPaymentTypeIds($account);

        if ($this->isMercadoPagoAccount($account) && ! in_array(self::MERCADOPAGO_PAYMENT_TYPE_ID, $ids, true))
        {
            $ids[] = self::MERCADOPAGO_PAYMENT_TYPE_ID;
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function acceptedTypeIds(PaymentAccount $account): array
    {
        $account->loadMissing('paymentTypes');

        if ($account->paymentTypes->isNotEmpty())
        {
            return $account->paymentTypes
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        $code = mb_strtoupper(trim((string) $account->code));

        if (isset(PaymentAccountCompatibilityService::DEFAULT_TYPES_BY_ACCOUNT_CODE[$code]))
        {
            return PaymentAccountCompatibilityService::DEFAULT_TYPES_BY_ACCOUNT_CODE[$code];
        }

        foreach (PaymentAccountCompatibilityService::DEFAULT_TYPES_BY_ACCOUNT_CODE as $prefix => $typeIds)
        {
            if (str_starts_with($code, $prefix.'_') || str_starts_with($code, $prefix.'-') || $code === $prefix)
            {
                return $typeIds;
            }
        }

        if ($this->isMercadoPagoAccount($account))
        {
            return [2, 12];
        }

        if ($this->looksLikeCashAccount($account))
        {
            return [self::CASH_PAYMENT_TYPE_ID];
        }

        if ($this->looksLikeTransferAccount($account))
        {
            return [2];
        }

        return [];
    }

    private function looksLikeCashAccount(PaymentAccount $account): bool
    {
        $code = mb_strtoupper((string) $account->code);
        $name = mb_strtolower((string) $account->name);

        if ($code === 'CASH' || str_contains($code, 'CASH'))
        {
            return true;
        }

        if (str_contains($name, 'efectivo') || preg_match('/\bcash\b/u', $name) === 1)
        {
            return true;
        }

        return str_contains($name, 'caja') && ! str_contains($name, 'ahorro');
    }

    private function looksLikeTransferAccount(PaymentAccount $account): bool
    {
        $code = mb_strtoupper((string) $account->code);
        $name = mb_strtolower((string) $account->name);

        if (str_contains($code, 'BANK') || str_contains($code, 'TRANSFER') || str_contains($code, 'BIZUM') || str_contains($code, 'WISE'))
        {
            return true;
        }

        return str_contains($name, 'banco')
            || str_contains($name, 'bank')
            || str_contains($name, 'transfer')
            || str_contains($name, 'bizum')
            || str_contains($name, 'wise')
            || str_contains($name, 'ahorro')
            || str_contains($name, 'rural');
    }

    /**
     * @param  array{amount: float, date: string, account_id: int, type_id: int, remarks?: string|null}  $data
     */
    public function register(User $user, Invoice $invoice, array $data): Payment
    {
        if (! $this->canRegisterPayment($user, $invoice))
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.not_allowed'),
            ]);
        }

        $amount = round((float) $data['amount'], 2);
        $balance = round((float) $invoice->balance, 2);

        if ($amount <= 0)
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.amount_invalid'),
            ]);
        }

        if ($amount > $balance)
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.amount_exceeds_balance'),
            ]);
        }

        $account = PaymentAccount::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('status', 1)
            ->whereKey($data['account_id'])
            ->first();

        if (! $account instanceof PaymentAccount)
        {
            throw ValidationException::withMessages([
                'account_id' => __('invoice_payment.errors.account_invalid'),
            ]);
        }

        $expectedCurrencyId = $invoice->currency_id ?? $this->invoiceCurrencyService->defaultCurrencyId();
        if ((int) $account->currency_id !== (int) $expectedCurrencyId)
        {
            throw ValidationException::withMessages([
                'account_id' => __('invoice_payment.errors.account_currency_mismatch'),
            ]);
        }

        $manualTypeIds = $this->invoiceFormPaymentTypeIds($account);

        if ($manualTypeIds === [])
        {
            throw ValidationException::withMessages([
                'account_id' => __('invoice_payment.errors.account_invalid'),
            ]);
        }

        if (! in_array((int) $data['type_id'], $manualTypeIds, true))
        {
            throw ValidationException::withMessages([
                'type_id' => __('invoice_payment.errors.type_not_allowed_for_account'),
            ]);
        }

        $transactionType = $invoice->operation === 'buy'
            ? TransactionType::EXPENSE
            : TransactionType::INCOME;

        $payment = Payment::query()->getModel()->getConnection()->transaction(function () use ($invoice, $data, $amount, $account, $transactionType): Payment
        {
            $payment = Payment::withoutGlobalScopes()->create([
                'team_id' => $invoice->team_id,
                'enterprise_id' => $invoice->enterprise_id,
                'transaction_type' => $transactionType,
                'date' => $data['date'],
                'invoice_id' => $invoice->id,
                'account_id' => $account->id,
                'type_id' => (int) $data['type_id'],
                'amount' => $amount,
                'remarks' => filled($data['remarks'] ?? null) ? $data['remarks'] : null,
                'status' => 2,
            ]);

            $invoice->balance = max(0, round((float) $invoice->balance - $amount, 2));
            if ((float) $invoice->balance <= 0)
            {
                $invoice->status = 2;
            }
            $invoice->save();

            $this->stripeOutOfBandPaymentService->markPaidFromPayment($payment);

            return $payment->fresh() ?? $payment;
        });

        $this->clientServiceStatusSyncService->refreshForInvoice($invoice->fresh() ?? $invoice);

        return $payment;
    }

    /**
     * Record a Mercado Pago collection against this invoice using the operation
     * number and identification code. The same operation can be split across
     * invoices when one deposit pays more than one document.
     *
     * @param  array{amount: float, date: string, account_id: int, type_id: int, remarks?: string|null, payment_sync_id?: int|null, mp_operation_number?: string|null, mp_identification_code?: string|null}  $data
     */
    public function registerMercadoPagoReference(User $user, Invoice $invoice, array $data): Payment
    {
        if (! $this->canRegisterPayment($user, $invoice) && ! $this->isPaymentRegistrationEligible($invoice))
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.not_allowed'),
            ]);
        }

        if (! $user->currentTeam || (int) $invoice->team_id !== (int) $user->currentTeam->id || ! $user->canManageTeam($user->currentTeam))
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.not_allowed'),
            ]);
        }

        $amount = round((float) $data['amount'], 2);
        $balance = round((float) $invoice->balance, 2);

        if ($amount <= 0)
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.amount_invalid'),
            ]);
        }

        if ($amount > $balance)
        {
            throw ValidationException::withMessages([
                'amount' => __('invoice_payment.errors.amount_exceeds_balance'),
            ]);
        }

        $account = PaymentAccount::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->where('status', 1)
            ->whereKey($data['account_id'])
            ->first();

        if (! $account instanceof PaymentAccount || ! $this->isMercadoPagoAccount($account))
        {
            throw ValidationException::withMessages([
                'account_id' => __('invoice_payment.errors.account_invalid'),
            ]);
        }

        $manualTypeIds = $this->invoiceFormPaymentTypeIds($account);
        if (! in_array((int) $data['type_id'], $manualTypeIds, true))
        {
            throw ValidationException::withMessages([
                'type_id' => __('invoice_payment.errors.type_not_allowed_for_account'),
            ]);
        }

        [$operation, $identification, $sync] = $this->resolveMercadoPagoReference($invoice, $data);

        if ($operation === '')
        {
            throw ValidationException::withMessages([
                'mp_operation_number' => __('invoice_payment.errors.operation_required'),
            ]);
        }

        if ($sync instanceof PaymentSync)
        {
            $allocated = $this->allocatedMercadoPagoAmount((int) $invoice->team_id, $operation);
            $available = $this->mercadoPagoMajorAmount($sync);
            if (($allocated + $amount) - $available > 0.05)
            {
                throw ValidationException::withMessages([
                    'amount' => __('invoice_payment.errors.operation_exceeds_sync'),
                ]);
            }
        }

        $remarks = filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null;
        if ($identification !== '' && ($sync === null || $sync->identificationCode() !== $identification))
        {
            $referenceLine = 'Ref: '.$identification;
            $remarks = $remarks === null || $remarks === ''
                ? $referenceLine
                : (str_contains($remarks, $referenceLine) ? $remarks : $referenceLine."\n".$remarks);
        }

        $transactionType = $invoice->operation === 'buy'
            ? TransactionType::EXPENSE
            : TransactionType::INCOME;

        $payment = Payment::query()->getModel()->getConnection()->transaction(function () use ($invoice, $data, $amount, $account, $transactionType, $operation, $remarks, $sync): Payment
        {
            $payment = $this->mercadoPagoOverpaymentService->consumeObservation(
                (int) $invoice->team_id,
                $operation,
                $invoice,
                $amount,
            );

            $consumedAmount = $payment instanceof Payment ? round((float) $payment->amount, 2) : 0.0;
            $pendingAmount = round($amount - $consumedAmount, 2);

            if ($pendingAmount > 0.05)
            {
                $payment = Payment::withoutGlobalScopes()->create([
                    'team_id' => $invoice->team_id,
                    'enterprise_id' => $invoice->enterprise_id,
                    'transaction_type' => $transactionType,
                    'date' => $data['date'],
                    'invoice_id' => $invoice->id,
                    'account_id' => $account->id,
                    'type_id' => (int) $data['type_id'],
                    'amount' => $pendingAmount,
                    'remarks' => $remarks,
                    'status' => 2,
                    'source_provider' => 'mercadopago',
                    'source_reference_id' => $this->nextMercadoPagoReference($operation, (int) $invoice->id),
                    'source_synced_at' => $sync?->last_synced_at ?? now(),
                ]);
            }

            $this->mercadoPagoOverpaymentService->parkUnusedSyncRemainder($sync, $payment);
            $this->stripeOutOfBandPaymentService->markPaidFromPayment($payment);

            $invoice->balance = max(0, round((float) $invoice->balance - $amount, 2));
            if ((float) $invoice->balance <= 0)
            {
                $invoice->status = 2;
            }
            $invoice->save();

            return $payment->fresh() ?? $payment;
        });

        $this->clientServiceStatusSyncService->refreshForInvoice($invoice->fresh() ?? $invoice);

        return $payment;
    }

    /**
     * @param  array{payment_sync_id?: int|null, mp_operation_number?: string|null, mp_identification_code?: string|null}  $data
     * @return array{0: string, 1: string, 2: PaymentSync|null}
     */
    private function resolveMercadoPagoReference(Invoice $invoice, array $data): array
    {
        $operation = trim((string) ($data['mp_operation_number'] ?? ''));
        $identification = trim((string) ($data['mp_identification_code'] ?? ''));
        $sync = null;

        $syncId = (int) ($data['payment_sync_id'] ?? 0);
        if ($syncId > 0)
        {
            $sync = PaymentSync::query()
                ->where('team_id', $invoice->team_id)
                ->where('provider', 'mercadopago')
                ->whereKey($syncId)
                ->first();
        }

        if ($operation === '' && $sync instanceof PaymentSync)
        {
            $operation = trim((string) $sync->external_id);
        }

        if ($operation !== '')
        {
            $matched = PaymentSync::query()
                ->where('team_id', $invoice->team_id)
                ->where('provider', 'mercadopago')
                ->where('external_id', $operation)
                ->first();

            if ($matched instanceof PaymentSync)
            {
                $sync = $matched;
            } elseif ($sync instanceof PaymentSync && trim((string) $sync->external_id) !== $operation)
            {
                $sync = null;
            }
        } elseif ($identification !== '')
        {
            $sync = $this->findMercadoPagoSyncByIdentification((int) $invoice->team_id, $identification);
            if ($sync instanceof PaymentSync)
            {
                $operation = trim((string) $sync->external_id);
            }
        }

        if ($identification === '' && $sync instanceof PaymentSync)
        {
            $identification = (string) ($sync->identificationCode() ?? '');
        }

        return [$operation, $identification, $sync instanceof PaymentSync ? $sync : null];
    }

    private function findMercadoPagoSyncByIdentification(int $teamId, string $identification): ?PaymentSync
    {
        $like = '%'.$identification.'%';
        $driver = PaymentSync::query()->getConnection()->getDriverName();

        return PaymentSync::query()
            ->where('team_id', $teamId)
            ->where('provider', 'mercadopago')
            ->whereRaw('LOWER(status) = ?', ['approved'])
            ->where(function ($query) use ($like, $driver): void
            {
                if ($driver === 'pgsql')
                {
                    $query->whereRaw('raw_payload::text ILIKE ?', [$like]);
                } else
                {
                    $query->where('raw_payload', 'like', $like);
                }
            })
            ->orderByDesc('id')
            ->first();
    }

    private function allocatedMercadoPagoAmount(int $teamId, string $operation): float
    {
        return round((float) Payment::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('source_provider', 'mercadopago')
            ->whereNotNull('invoice_id')
            ->where('status', '!=', 0)
            ->where(function ($query) use ($operation): void
            {
                $query->where('source_reference_id', $operation)
                    ->orWhere('source_reference_id', 'like', $operation.':%');
            })
            ->sum('amount'), 2);
    }

    private function mercadoPagoMajorAmount(PaymentSync $sync): float
    {
        $currency = strtoupper((string) $sync->currency);
        $cents = (int) $sync->amount_net_cents;

        if (in_array($currency, ['CLP', 'UYU', 'PYG'], true))
        {
            return (float) $cents;
        }

        return round($cents / 100, 2);
    }

    private function nextMercadoPagoReference(string $operation, int $invoiceId): string
    {
        $taken = Payment::withoutGlobalScopes()
            ->where('source_provider', 'mercadopago')
            ->where('source_reference_id', $operation)
            ->exists();

        if (! $taken)
        {
            return $operation;
        }

        $candidate = $operation.':'.$invoiceId;
        $suffix = 2;

        while (Payment::withoutGlobalScopes()
            ->where('source_provider', 'mercadopago')
            ->where('source_reference_id', $candidate)
            ->exists())
        {
            $candidate = $operation.':'.$invoiceId.':'.$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
