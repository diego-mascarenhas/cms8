<?php

namespace App\Services\Currency;

use App\Models\ExchangeRate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class MissingExchangeRateFiller
{
    /** @var array<string, true> */
    private array $attempted = [];

    public function __construct(
        private readonly BcraExchangeRateClient $bcraClient,
        private readonly FrankfurterExchangeRateClient $frankfurterClient,
    ) {}

    /**
     * Fetch and store the daily quotes needed to convert $from → $to across a date span.
     */
    public function ensure(string $from, string $to, Carbon $fromDate, Carbon $toDate): void
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));

        if ($from === '' || $to === '' || $from === $to)
        {
            return;
        }

        if (ExchangeRate::rateOnOrBeforeDate($from, $to, $toDate) !== null)
        {
            return;
        }

        $rangeFrom = $fromDate->copy()->subDays(7)->startOfDay();
        $rangeTo = $toDate->copy()->startOfDay();
        if ($rangeTo->greaterThan(Carbon::today()))
        {
            $rangeTo = Carbon::today();
        }

        if ($rangeFrom->greaterThan($rangeTo))
        {
            $rangeFrom = $rangeTo->copy();
        }

        $attemptKey = $from.'|'.$to.'|'.$rangeFrom->toDateString().'|'.$rangeTo->toDateString();
        if (isset($this->attempted[$attemptKey]))
        {
            return;
        }

        $this->attempted[$attemptKey] = true;

        $needed = array_values(array_unique(array_filter(
            [$from, $to],
            fn (string $currency): bool => $currency !== 'USD',
        )));

        if (in_array('ARS', $needed, true))
        {
            $this->storeBcra($rangeFrom, $rangeTo);
        }

        $frankfurterSymbols = array_values(array_filter(
            $needed,
            fn (string $currency): bool => $currency !== 'ARS',
        ));

        if ($frankfurterSymbols !== [])
        {
            $this->storeFrankfurter($rangeFrom, $rangeTo, $frankfurterSymbols);
        }
    }

    private function storeBcra(Carbon $from, Carbon $to): void
    {
        $result = $this->bcraClient->fetchUsdQuotesForRange($from->toDateString(), $to->toDateString());

        if (! ($result['success'] ?? false))
        {
            Log::warning('exchange_rates.missing_fill_bcra_failed', [
                'message' => $result['error'] ?? 'request failed',
            ]);

            return;
        }

        foreach ($result['quotes'] ?? [] as $quote)
        {
            $date = (string) ($quote['fecha'] ?? '');
            $rate = (float) ($quote['rate'] ?? 0);

            if ($date === '' || $rate <= 0)
            {
                continue;
            }

            ExchangeRate::storeDailyIfChanged('USD', 'ARS', $date, $rate);
        }
    }

    /**
     * @param  list<string>  $symbols
     */
    private function storeFrankfurter(Carbon $from, Carbon $to, array $symbols): void
    {
        $result = $this->frankfurterClient->fetchQuotesForRange(
            $from->toDateString(),
            $to->toDateString(),
            'USD',
            $symbols,
        );

        if (! ($result['success'] ?? false))
        {
            Log::warning('exchange_rates.missing_fill_frankfurter_failed', [
                'message' => $result['error'] ?? 'request failed',
            ]);

            return;
        }

        foreach ($result['quotes'] ?? [] as $quote)
        {
            $date = (string) ($quote['fecha'] ?? '');
            $rates = is_array($quote['rates'] ?? null) ? $quote['rates'] : [];

            if ($date === '')
            {
                continue;
            }

            foreach ($symbols as $symbol)
            {
                $rate = $rates[$symbol] ?? null;
                if (! is_numeric($rate) || (float) $rate <= 0)
                {
                    continue;
                }

                ExchangeRate::storeDailyIfChanged('USD', $symbol, $date, (float) $rate);
            }
        }
    }
}
