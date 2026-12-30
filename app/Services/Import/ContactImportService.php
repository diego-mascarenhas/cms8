<?php

namespace App\Services\Import;

use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class ContactImportService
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
        $record = $this->normalizeRecord($record);

        $validator = Validator::make($record, $this->rules());
        if ($validator->fails())
        {
            return $this->failed($sourceReferenceId, $index, $validator->errors()->first());
        }

        $payload = $validator->validated();
        $phoneError = $this->phoneError($payload);
        if ($phoneError !== null)
        {
            return $this->failed($sourceReferenceId, $index, $phoneError);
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
            return DB::transaction(function () use ($team, $sourceProvider, $payload, $enterprise, $index)
            {
                $contact = Contact::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('team_id', $team->id)
                    ->where('source_provider', $sourceProvider)
                    ->where('source_reference_id', $payload['source_reference_id'])
                    ->first();

                $created = $contact === null;
                $attributes = $this->contactAttributes($team, $sourceProvider, $payload, $created, $contact);

                if ($created)
                {
                    $contact = Contact::withoutGlobalScopes()->create($attributes);
                } else
                {
                    if ($contact->trashed())
                    {
                        $contact->restore();
                    }

                    $contact->fill($attributes);
                    $contact->save();
                }

                $this->linkEnterprise($contact, $enterprise);

                return [
                    'index' => $index,
                    'source_reference_id' => $payload['source_reference_id'],
                    'status' => $created ? 'created' : 'updated',
                    'id' => $contact->id,
                    'error' => null,
                ];
            });
        } catch (Throwable $exception)
        {
            report($exception);

            return $this->failed($sourceReferenceId, $index, 'Unable to import contact.');
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function normalizeRecord(array $record): array
    {
        foreach (['source_reference_id', 'enterprise_source_reference_id', 'name', 'surname', 'email', 'phone', 'whatsapp', 'title', 'role'] as $field)
        {
            if (array_key_exists($field, $record) && (is_int($record[$field]) || is_float($record[$field])))
            {
                $record[$field] = (string) $record[$field];
            }

            if (array_key_exists($field, $record) && is_string($record[$field]))
            {
                $record[$field] = trim($record[$field]);
            }
        }

        foreach (['email', 'phone', 'whatsapp', 'surname', 'title', 'role'] as $field)
        {
            if (array_key_exists($field, $record) && $record[$field] === '')
            {
                $record[$field] = null;
            }
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'source_reference_id' => ['required', 'string', 'max:255'],
            'enterprise_source_reference_id' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'surname' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'whatsapp' => ['nullable', 'string', 'max:40'],
            'title' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'birthday' => ['nullable', 'date'],
            'profile' => ['nullable', 'string'],
            'country' => ['nullable', 'integer', Rule::exists('countries', 'id')],
            'language' => ['nullable', 'string', 'size:2', Rule::exists('languages', 'code')],
            'status_id' => ['nullable', 'integer', Rule::exists('contact_statuses', 'id')],
            'source_id' => ['nullable', 'integer', Rule::exists('sources', 'id')],
            'valoration_id' => ['nullable', 'integer', Rule::exists('contact_valorations', 'id')],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function contactAttributes(Team $team, string $sourceProvider, array $payload, bool $created, ?Contact $contact): array
    {
        $attributes = [
            'team_id' => $team->id,
            'source_provider' => $sourceProvider,
            'source_reference_id' => $payload['source_reference_id'],
            'name' => $payload['name'],
        ];

        foreach ([
            'surname',
            'title',
            'role',
            'birthday',
            'profile',
            'country',
            'language',
            'status_id',
            'source_id',
            'valoration_id',
        ] as $field)
        {
            if (array_key_exists($field, $payload))
            {
                $attributes[$field] = $payload[$field];
            }
        }

        if (array_key_exists('email', $payload))
        {
            $email = is_string($payload['email']) ? mb_strtolower(trim($payload['email'])) : $payload['email'];
            $attributes['email'] = $email === '' ? null : $email;
        }

        $phone = $this->resolvedPhone($payload);
        if ($phone['present'])
        {
            $attributes['phone'] = $phone['digits'];
        }

        $whatsappDigits = $this->digitsOrNull($payload['whatsapp'] ?? null);
        if (array_key_exists('whatsapp', $payload) && $whatsappDigits !== null)
        {
            $phoneDigits = $phone['present'] ? $phone['digits'] : ($contact?->phone !== null ? (int) $contact->phone : null);
            if ($phoneDigits !== $whatsappDigits)
            {
                $data = (array) ($contact?->data ?? []);
                $data['whatsapp'] = $whatsappDigits;
                $attributes['data'] = $data;
            }
        }

        if ($created)
        {
            $attributes['creator_id'] = $team->user_id;
            $attributes['responsible_id'] = $team->user_id;
            $attributes['status_id'] = $attributes['status_id'] ?? 1;
            $attributes['language'] = $attributes['language'] ?? 'es';
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{present: bool, digits: int|null}
     */
    private function resolvedPhone(array $payload): array
    {
        if (array_key_exists('phone', $payload))
        {
            return [
                'present' => true,
                'digits' => $this->digitsOrNull($payload['phone']),
            ];
        }

        if (array_key_exists('whatsapp', $payload))
        {
            return [
                'present' => true,
                'digits' => $this->digitsOrNull($payload['whatsapp']),
            ];
        }

        return [
            'present' => false,
            'digits' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function phoneError(array $payload): ?string
    {
        foreach (['phone', 'whatsapp'] as $field)
        {
            if (! array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '')
            {
                continue;
            }

            $digits = $this->digitsOrNull($payload[$field]);
            if ($digits === null)
            {
                return 'The '.$field.' field must contain digits.';
            }

            if (strlen((string) $digits) > 19)
            {
                return 'The '.$field.' field is too long.';
            }
        }

        return null;
    }

    private function digitsOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '')
        {
            return null;
        }

        $digits = preg_replace('/[^\d]/', '', (string) $value);

        return $digits !== '' ? (int) $digits : null;
    }

    private function linkEnterprise(Contact $contact, Enterprise $enterprise): void
    {
        $contact->enterprises()->syncWithoutDetaching([$enterprise->id]);
        $contact->current_enterprise_id = $enterprise->id;
        $contact->save();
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
