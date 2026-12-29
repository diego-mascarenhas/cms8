<?php

namespace App\Services\Import;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Team;
use App\Services\Finance\InvoiceCurrencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class InvoiceImportService
{
    public function __construct(
        private readonly InvoiceCurrencyService $currencyService,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    public function importBatch(Team $team, string $sourceProvider, array $records): array
    {
        $results = [];

        foreach ($records as $index => $record)
        {
            $results[] = $this->importRecord($team, $sourceProvider, is_array($record) ? $record : [], $index);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function importRecord(Team $team, string $sourceProvider, array $record, int $index): array
    {
        $sourceReferenceId = isset($record['source_reference_id']) ? trim((string) $record['source_reference_id']) : '';

        $validator = Validator::make($record, $this->rules());
        if ($validator->fails())
        {
            return $this->failed($sourceReferenceId, $index, $validator->errors()->first());
        }

        $payload = $validator->validated();

        if (str_starts_with((string) $payload['source_reference_id'], 'cn_'))
        {
            return $this->failed($sourceReferenceId, $index, 'source_reference_id must not start with cn_.');
        }

        $currencyId = $this->currencyService->currencyIdFromIsoCode($payload['currency']);
        if ($currencyId === null)
        {
            return $this->failed($sourceReferenceId, $index, 'Unknown currency code.');
        }

        $enterprise = Enterprise::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_provider', $sourceProvider)
            ->where('source_reference_id', $payload['enterprise_source_reference_id'])
            ->first();

        if (! $enterprise instanceof Enterprise)
        {
            return $this->failed($sourceReferenceId, $index, 'Company source_reference_id was not found for this team.');
        }

        try
        {
            return DB::transaction(function () use ($team, $sourceProvider, $payload, $currencyId, $enterprise, $index)
            {
                $invoice = Invoice::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('team_id', $team->id)
                    ->where('source_provider', $sourceProvider)
                    ->where('source_reference_id', $payload['source_reference_id'])
                    ->first();

                $created = $invoice === null;
                $attributes = [
                    'team_id' => $team->id,
                    'enterprise_id' => $enterprise->id,
                    'type_id' => $payload['type_id'],
                    'operation' => $payload['operation'],
                    'number' => $payload['number'],
                    'date' => $payload['date'],
                    'due_date' => $payload['due_date'] ?? null,
                    'gross_amount' => $payload['gross_amount'],
                    'discount' => $payload['discount'] ?? null,
                    'total_amount' => $payload['total_amount'],
                    'balance' => $payload['balance'],
                    'status' => $payload['status'],
                    'currency_id' => $currencyId,
                    'source_provider' => $sourceProvider,
                    'source_reference_id' => $payload['source_reference_id'],
                    'source_synced_at' => now(),
                ];

                if ($created)
                {
                    $invoice = Invoice::withoutGlobalScopes()->create($attributes);
                } else
                {
                    if ($invoice->trashed())
                    {
                        $invoice->restore();
                    }

                    $invoice->fill($attributes);
                    $invoice->save();
                }

                if (array_key_exists('items', $payload) && is_array($payload['items']))
                {
                    $this->replaceItems($invoice, $payload['items']);
                }

                return [
                    'index' => $index,
                    'source_reference_id' => $payload['source_reference_id'],
                    'status' => $created ? 'created' : 'updated',
                    'id' => $invoice->id,
                    'error' => null,
                ];
            });
        } catch (Throwable $exception)
        {
            report($exception);

            return $this->failed($sourceReferenceId, $index, 'Unable to import invoice.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $maxAmount = (float) config('import.max_amount', 99999999.99);

        return [
            'source_reference_id' => ['required', 'string', 'max:255'],
            'enterprise_source_reference_id' => ['required', 'string', 'max:255'],
            'number' => ['required', 'string', 'max:255'],
            'type_id' => ['required', 'integer', Rule::exists('invoice_types', 'id')],
            'operation' => ['required', 'string', Rule::in(['sell', 'buy'])],
            'date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'gross_amount' => ['required', 'numeric', 'min:0', 'max:'.$maxAmount],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:'.$maxAmount],
            'total_amount' => ['required', 'numeric', 'min:0', 'max:'.$maxAmount],
            'balance' => ['required', 'numeric', 'min:0', 'max:'.$maxAmount],
            'status' => ['required', 'integer', 'min:1', 'max:9'],
            'currency' => ['required', 'string', 'size:3'],
            'items' => ['nullable', 'array'],
            'items.*.description' => ['required_with:items', 'string'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_price' => ['required_with:items', 'numeric'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_percentage' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function replaceItems(Invoice $invoice, array $items): void
    {
        InvoiceItem::query()->where('invoice_id', $invoice->id)->delete();

        foreach ($items as $item)
        {
            InvoiceItem::query()->create([
                'invoice_id' => $invoice->id,
                'description' => $item['description'],
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => $item['unit_price'],
                'discount' => $item['discount'] ?? 0,
                'tax_percentage' => $item['tax_percentage'] ?? 0,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(string $sourceReferenceId, int $index, string $error): array
    {
        return [
            'index' => $index,
            'source_reference_id' => $sourceReferenceId !== '' ? $sourceReferenceId : null,
            'status' => 'failed',
            'id' => null,
            'error' => $error,
        ];
    }
}
