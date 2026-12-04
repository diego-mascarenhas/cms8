<?php

namespace App\Services\Currency;

use App\Models\ExchangeRate;
use Illuminate\Validation\ValidationException;

class QuoteMoneyConverter
{
    public function convert(float $amount, string $from, string $to): float
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        $amount = round($amount, 2);

        if ($from === '' || $to === '' || $from === $to)
        {
            return $amount;
        }

        $converted = ExchangeRate::convert($amount, $from, $to);
        if ($converted === null)
        {
            throw ValidationException::withMessages([
                'currency_id' => __('No hay cotización para convertir de :from a :to.', [
                    'from' => $from,
                    'to' => $to,
                ]),
            ]);
        }

        return round($converted, 2);
    }
}
