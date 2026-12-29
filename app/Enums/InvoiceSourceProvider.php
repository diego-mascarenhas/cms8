<?php

namespace App\Enums;

enum InvoiceSourceProvider: string
{
    case Manual = 'manual';
    case Stripe = 'stripe';
    case MercadoPago = 'mercadopago';
    case Paypal = 'paypal';
    case Cuentica = 'cuentica';
    case IdoneoImport = 'idoneo_import';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
