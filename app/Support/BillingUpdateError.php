<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Stripe\Exception\ApiErrorException;
use Throwable;

/**
 * Spanish, field-specific copy for a failed billing-data save.
 * Stripe and database exceptions stay in the log; the UI gets the cause.
 */
class BillingUpdateError
{
    /**
     * @return array{message: string, errors: array<string, list<string>>}
     */
    public static function fromThrowable(Throwable $e, ?string $field = null): array
    {
        if ($e instanceof QueryException)
        {
            return self::payload(self::opaqueMessage());
        }

        if ($e instanceof ApiErrorException)
        {
            return self::fromStripe($e, $field);
        }

        $message = trim($e->getMessage());
        if (self::isOpaque($message))
        {
            if ($field === 'tax_id')
            {
                return self::payload(self::rejectedTaxId(), 'tax_id');
            }

            if ($field === 'phone')
            {
                return self::payload(self::invalidPhone(), 'phone');
            }

            return self::payload(self::opaqueMessage());
        }

        if (self::looksLikePhone($message))
        {
            return self::payload(self::invalidPhone(), 'phone');
        }

        if ($field === 'tax_id' || self::looksLikeTaxId($message))
        {
            return self::payload(self::rejectedTaxId($message), 'tax_id');
        }

        return self::payload(self::opaqueMessage());
    }

    public static function invalidPhone(): string
    {
        return 'El WhatsApp no es un número válido. Usá el formato internacional, con código de país. Por ejemplo: +54 9 11 0000-0000.';
    }

    public static function isDialable(string $normalized): bool
    {
        return preg_match('/^\+[1-9]\d{7,14}$/', $normalized) === 1;
    }

    public static function taxIdForCountry(string $country): string
    {
        return match (strtoupper($country))
        {
            'AR' => 'El CUIT no es válido. Tiene que tener 11 dígitos y el dígito verificador correcto.',
            'ES' => 'La identificación fiscal de España no es válida. Revisá el NIF, NIE o CIF.',
            'MX' => 'El RFC no es válido. Tiene que tener 12 o 13 caracteres.',
            'CL' => 'El RUT no es válido para Chile.',
            'CO' => 'El NIT no es válido para Colombia. Tiene que tener 9 o 10 dígitos.',
            'PE' => 'El RUC no es válido para Perú. Tiene que tener 11 dígitos.',
            'UY' => 'El RUT no es válido para Uruguay. Tiene que tener 12 dígitos.',
            default => 'La identificación fiscal no es válida para el país seleccionado.',
        };
    }

    public static function opaqueMessage(): string
    {
        return 'No se pudieron guardar los datos de facturación. Revisá la identificación fiscal y el WhatsApp.';
    }

    /**
     * @return array{message: string, errors: array<string, list<string>>}
     */
    private static function payload(string $message, ?string $field = null): array
    {
        $errors = [];
        if ($field !== null)
        {
            $errors[$field] = [$message];
        }

        return [
            'message' => $message,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{message: string, errors: array<string, list<string>>}
     */
    private static function fromStripe(ApiErrorException $e, ?string $field): array
    {
        $err = $e->getError();
        $param = (string) ($err->param ?? '');
        $code = (string) ($err->code ?? $e->getStripeCode() ?? '');
        $message = (string) ($err->message ?? $e->getMessage());

        if ($param === 'phone' || self::looksLikePhone($message))
        {
            return self::payload(self::invalidPhone(), 'phone');
        }

        if ($code === 'tax_id_invalid' || $field === 'tax_id' || self::looksLikeTaxId($message))
        {
            return self::payload(self::rejectedTaxId($message), 'tax_id');
        }

        if (StripeErrorMessage::isMissingCustomer($e))
        {
            return self::payload('No encontramos el cliente de facturación en Stripe. Volvé a intentar.');
        }

        return self::payload(self::opaqueMessage());
    }

    private static function rejectedTaxId(string $stripeMessage = ''): string
    {
        $lower = strtolower($stripeMessage);

        if (str_contains($lower, 'ar_cuit') || str_contains($lower, 'cuit'))
        {
            return 'Stripe no aceptó el CUIT. Revisá que tenga 11 dígitos y que el verificador sea correcto.';
        }

        if (str_contains($lower, 'eu_vat') || str_contains($lower, 'es_cif') || str_contains($lower, 'nif'))
        {
            return 'Stripe no aceptó la identificación fiscal de España. Revisá el NIF, NIE o CIF.';
        }

        if (str_contains($lower, 'mx_rfc') || str_contains($lower, 'rfc'))
        {
            return 'Stripe no aceptó el RFC. Revisá que tenga 12 o 13 caracteres.';
        }

        return 'Stripe no aceptó la identificación fiscal para el país seleccionado. Revisá el número y el país.';
    }

    private static function looksLikePhone(string $message): bool
    {
        return preg_match('/phone number|teléfono|whatsapp/i', $message) === 1;
    }

    private static function looksLikeTaxId(string $message): bool
    {
        return preg_match('/tax[_ ]?id|ar_cuit|eu_vat|es_cif|mx_rfc|\bcuit\b|\brfc\b|\bnif\b/i', $message) === 1;
    }

    private static function isOpaque(string $message): bool
    {
        return $message === '' || preg_match('/^(server error|internal server error)$/i', $message) === 1;
    }
}
