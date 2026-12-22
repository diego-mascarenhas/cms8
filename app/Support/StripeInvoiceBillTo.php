<?php

namespace App\Support;

use App\Models\Country;
use App\Models\Invoice;
use App\Models\InvoiceSync;

class StripeInvoiceBillTo
{
    public function __construct(
        public readonly string $name,
        public readonly string $taxId,
        public readonly string $fiscalCondition,
        public readonly string $address,
        public readonly string $localityLine,
        public readonly string $country,
        public readonly string $phone,
        public readonly string $email,
    ) {}

    public static function forInvoice(Invoice $invoice): ?self
    {
        $sync = $invoice->relationLoaded('stripeInvoiceSync')
            ? $invoice->stripeInvoiceSync
            : $invoice->stripeInvoiceSync()->first();

        if (strtolower((string) $invoice->source_provider) === 'stripe' && $sync instanceof InvoiceSync)
        {
            $stripe = self::fromStripe($sync);
            if ($stripe->name !== '' || $stripe->taxId !== '' || $stripe->fiscalCondition !== '' || $stripe->hasContact())
            {
                return $stripe;
            }
        }

        return self::fromLocal($invoice);
    }

    public function hasContact(): bool
    {
        return $this->address !== ''
            || $this->localityLine !== ''
            || $this->country !== ''
            || $this->phone !== ''
            || $this->email !== '';
    }

    private static function fromStripe(InvoiceSync $sync): self
    {
        $payload = is_array($sync->raw_payload) ? $sync->raw_payload : [];
        $address = self::stripeAddress($payload);
        $countryCode = self::firstFilled([
            $address['country'] ?? null,
            $sync->customer_address_country,
            data_get($payload, 'customer_address.country'),
            data_get($payload, 'customer_details.address.country'),
        ]);

        return new self(
            name: self::firstFilled([
                $sync->customer_name,
                data_get($payload, 'customer_name'),
                data_get($payload, 'customer_details.name'),
            ]),
            taxId: self::firstFilled([
                $sync->customer_tax_id,
                data_get($payload, 'customer_tax_ids.0.value'),
                data_get($payload, 'customer_details.tax_ids.0.value'),
            ]),
            fiscalCondition: self::stripeFiscalCondition($payload),
            address: self::joinLines([
                $address['line1'] ?? '',
                $address['line2'] ?? '',
            ]),
            localityLine: trim(implode(' ', array_filter([
                trim((string) ($address['city'] ?? '')),
                trim((string) ($address['postal_code'] ?? '')),
            ]))),
            country: self::countryLabel($countryCode),
            phone: self::firstFilled([
                data_get($payload, 'customer_phone'),
                data_get($payload, 'customer_details.phone'),
            ]),
            email: self::firstFilled([
                $sync->customer_email,
                data_get($payload, 'customer_email'),
                data_get($payload, 'customer_details.email'),
            ]),
        );
    }

    private static function fromLocal(Invoice $invoice): ?self
    {
        $enterprise = $invoice->enterprise;
        if ($enterprise === null)
        {
            return null;
        }

        $billingAddress = $invoice->billingAddress
            ?? $enterprise->enterpriseBillingAddresses?->firstWhere('status', 1)
            ?? $enterprise->enterpriseBillingAddresses?->first();

        return new self(
            name: trim((string) ($billingAddress?->name ?: $enterprise->name)),
            taxId: trim((string) ($billingAddress?->identification_number ?? '')),
            fiscalCondition: trim((string) ($billingAddress?->taxStatusType?->label() ?? '')),
            address: trim((string) ($billingAddress?->address ?: $enterprise->address)),
            localityLine: trim(implode(' ', array_filter([
                trim((string) ($billingAddress?->locality ?: $enterprise->locality)),
                trim((string) ($billingAddress?->postal_code ?: $enterprise->postal_code)),
            ]))),
            country: '',
            phone: trim((string) $enterprise->phone),
            email: trim((string) $enterprise->email),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function stripeAddress(array $payload): array
    {
        $address = data_get($payload, 'customer_address');
        if (! is_array($address) || $address === [])
        {
            $address = data_get($payload, 'customer_details.address');
        }

        return is_array($address) ? $address : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function stripeFiscalCondition(array $payload): string
    {
        $exempt = strtolower(self::firstFilled([
            data_get($payload, 'customer_tax_exempt'),
            data_get($payload, 'customer_details.tax_exempt'),
        ]));

        return match ($exempt)
        {
            'exempt' => (string) __('tax_status.Exempt from tax'),
            'reverse' => 'Inversión del sujeto pasivo',
            default => '',
        };
    }

    private static function countryLabel(string $code): string
    {
        if ($code === '')
        {
            return '';
        }

        $name = Country::query()->where('code', strtolower($code))->value('name');

        return is_string($name) && $name !== '' ? $name : strtoupper($code);
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function firstFilled(array $values): string
    {
        foreach ($values as $value)
        {
            $text = trim((string) $value);
            if ($text !== '')
            {
                return $text;
            }
        }

        return '';
    }

    /**
     * @param  list<string>  $lines
     */
    private static function joinLines(array $lines): string
    {
        return implode(', ', array_values(array_filter(
            array_map(trim(...), $lines),
            fn (string $line): bool => $line !== '',
        )));
    }
}
