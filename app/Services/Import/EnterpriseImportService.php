<?php

namespace App\Services\Import;

use App\Models\Enterprise;
use App\Models\EnterpriseBillingAddress;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class EnterpriseImportService
{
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

        try
        {
            return DB::transaction(function () use ($team, $sourceProvider, $payload, $index)
            {
                $enterprise = Enterprise::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('team_id', $team->id)
                    ->where('source_provider', $sourceProvider)
                    ->where('source_reference_id', $payload['source_reference_id'])
                    ->first();

                $created = $enterprise === null;
                $attributes = $this->enterpriseAttributes($team, $sourceProvider, $payload, $created);

                if ($created)
                {
                    $enterprise = Enterprise::withoutGlobalScopes()->create($attributes);
                } else
                {
                    if ($enterprise->trashed())
                    {
                        $enterprise->restore();
                    }

                    $enterprise->fill($attributes);
                    $enterprise->save();
                }

                $this->syncBillingAddress($enterprise, $payload);

                return [
                    'index' => $index,
                    'source_reference_id' => $payload['source_reference_id'],
                    'status' => $created ? 'created' : 'updated',
                    'id' => $enterprise->id,
                    'error' => null,
                ];
            });
        } catch (Throwable $exception)
        {
            report($exception);

            return $this->failed($sourceReferenceId, $index, 'Unable to import company.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'source_reference_id' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'type_id' => ['required', 'integer', Rule::exists('enterprise_types', 'id')],
            'status_id' => ['required', 'integer', Rule::exists('enterprise_statuses', 'id')],
            'code' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'locality' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:255'],
            'billing_name' => ['nullable', 'string', 'max:255'],
            'identification_number' => ['nullable', 'string', 'max:50'],
            'tax_status_type_id' => ['nullable', 'integer', Rule::exists('enterprise_tax_status_types', 'id')],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function enterpriseAttributes(Team $team, string $sourceProvider, array $payload, bool $created): array
    {
        $attributes = [
            'team_id' => $team->id,
            'source_provider' => $sourceProvider,
            'source_reference_id' => $payload['source_reference_id'],
            'name' => $payload['name'],
            'type_id' => $payload['type_id'],
            'status_id' => $payload['status_id'],
        ];

        foreach ([
            'code',
            'email',
            'phone',
            'whatsapp',
            'website',
            'address',
            'postal_code',
            'locality',
            'province',
            'country',
        ] as $field)
        {
            if (array_key_exists($field, $payload))
            {
                $attributes[$field] = $payload[$field];
            }
        }

        if ($created)
        {
            $attributes['creator_id'] = $team->user_id;
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function syncBillingAddress(Enterprise $enterprise, array $payload): void
    {
        $hasBilling = filled($payload['billing_name'] ?? null)
            || filled($payload['identification_number'] ?? null)
            || filled($payload['tax_status_type_id'] ?? null);

        if (! $hasBilling)
        {
            return;
        }

        $address = EnterpriseBillingAddress::withTrashed()
            ->where('enterprise_id', $enterprise->id)
            ->orderByDesc('id')
            ->first();

        $attributes = [
            'enterprise_id' => $enterprise->id,
            'name' => $payload['billing_name'] ?? ($address?->name ?: $enterprise->name),
            'address' => $payload['address'] ?? $enterprise->address,
            'postal_code' => $payload['postal_code'] ?? $enterprise->postal_code,
            'locality' => $payload['locality'] ?? $enterprise->locality,
            'province' => $payload['province'] ?? $enterprise->province,
            'country' => $payload['country'] ?? $enterprise->country,
            'status' => 1,
        ];

        if (array_key_exists('identification_number', $payload))
        {
            $attributes['identification_number'] = $payload['identification_number'];
        } elseif ($address === null)
        {
            $attributes['identification_number'] = null;
        }

        if (array_key_exists('tax_status_type_id', $payload))
        {
            $attributes['tax_status_type_id'] = $payload['tax_status_type_id'];
        } elseif ($address === null)
        {
            $attributes['tax_status_type_id'] = 1;
        }

        if ($address === null)
        {
            EnterpriseBillingAddress::query()->create($attributes);

            return;
        }

        if ($address->trashed())
        {
            $address->restore();
        }

        $address->fill($attributes);
        $address->save();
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
