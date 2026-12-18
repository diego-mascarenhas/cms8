<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\PaymentSync;
use App\Models\Team;
use App\Services\Finance\InvoiceElectronicPaymentLinkService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class MercadoPagoPaymentSyncSearch
{
    public function __construct(
        private readonly MercadoPagoPaymentSyncUpserter $upserter,
        private readonly InvoiceElectronicPaymentLinkService $labels,
    ) {}

    /**
     * Approved Mercado Pago syncs matching an operation id, identification code,
     * payer, or note (invoice number). Not limited to the newest rows.
     *
     * @return Collection<int, PaymentSync>
     */
    public function search(int $teamId, string $term, bool $pendingOnly = true, int $limit = 25): Collection
    {
        $term = trim($term);
        if (mb_strlen($term) < 3)
        {
            return collect();
        }

        $query = $this->baseQuery($teamId, $pendingOnly);
        $this->applyTextMatch($query, $term);

        $matches = $query
            ->orderByDesc('charge_created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($matches->isNotEmpty() || preg_match('/^\d{8,20}$/', $term) !== 1)
        {
            return $matches;
        }

        $fetched = $this->fetchByOperationId($teamId, $term);
        if (! $fetched instanceof PaymentSync)
        {
            return $matches;
        }

        if ($pendingOnly && ! $this->isPending($fetched))
        {
            return collect();
        }

        return collect([$fetched]);
    }

    /**
     * @return array{id: int, text: string, assign_url: string, operation_number: string, identification_code: string|null, amount: float, date: string|null}
     */
    public function option(PaymentSync $sync): array
    {
        $text = $this->labels->labelForSync($sync);
        $description = trim((string) $sync->description);
        if ($description !== '' && ! str_contains($text, $description))
        {
            $text .= ' · '.$description;
        }

        $currency = strtoupper((string) $sync->currency);
        $cents = (int) $sync->amount_net_cents;
        $amount = in_array($currency, ['CLP', 'UYU', 'PYG'], true)
            ? (float) $cents
            : round($cents / 100, 2);

        return [
            'id' => (int) $sync->id,
            'text' => $text,
            'assign_url' => route('payments.syncs.mercadopago.assign', $sync),
            'operation_number' => (string) $sync->external_id,
            'identification_code' => $sync->identificationCode(),
            'amount' => $amount,
            'date' => $sync->charge_created_at?->toDateString(),
        ];
    }

    public function applyTextMatch(Builder $query, string $term): void
    {
        $like = '%'.$this->escapeLike(trim($term)).'%';
        $driver = $query->getConnection()->getDriverName();
        $operator = $driver === 'pgsql' ? 'ilike' : 'like';

        $query->where(function (Builder $inner) use ($like, $operator, $driver): void
        {
            $inner->where('external_id', $operator, $like)
                ->orWhere('description', $operator, $like)
                ->orWhere('invoice_external_id', $operator, $like)
                ->orWhere('customer_email', $operator, $like)
                ->orWhere('customer_id', $operator, $like);

            if ($driver === 'pgsql')
            {
                $inner->orWhereRaw('raw_payload::text ILIKE ?', [$like]);
            } else
            {
                $inner->orWhere('raw_payload', 'like', $like);
            }
        });
    }

    private function baseQuery(int $teamId, bool $pendingOnly): Builder
    {
        $query = PaymentSync::query()
            ->where('team_id', $teamId)
            ->where('provider', 'mercadopago')
            ->whereRaw('LOWER(status) = ?', ['approved']);

        if ($pendingOnly)
        {
            $query->pendingAssignment()->where('amount_net_cents', '>', 0);
        }

        return $query;
    }

    private function fetchByOperationId(int $teamId, string $operationId): ?PaymentSync
    {
        $team = Team::query()->find($teamId);
        if (! $team instanceof Team)
        {
            return null;
        }

        $token = trim((string) $team->getSetting('mercadopago_access_token'));
        if ($token === '')
        {
            return null;
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(20)
            ->get('https://api.mercadopago.com/v1/payments/'.$operationId);

        if (! $response->successful())
        {
            return null;
        }

        $payload = $response->json();
        if (! is_array($payload) || ! isset($payload['id']))
        {
            return null;
        }

        return $this->upserter->upsertFromPayload($teamId, $payload);
    }

    private function isPending(PaymentSync $sync): bool
    {
        if ($sync->dismissed_at !== null || strtolower((string) $sync->status) !== 'approved')
        {
            return false;
        }

        if ((int) $sync->amount_net_cents <= 0)
        {
            return false;
        }

        $externalId = (string) $sync->external_id;

        return ! Payment::withoutGlobalScopes()
            ->where('team_id', $sync->team_id)
            ->where('source_provider', 'mercadopago')
            ->where(function ($query) use ($externalId): void
            {
                $query->where('source_reference_id', $externalId)
                    ->orWhere('source_reference_id', 'like', $externalId.':%');
            })
            ->exists();
    }

    private function escapeLike(string $term): string
    {
        return addcslashes($term, '%_\\');
    }
}
