<?php

namespace App\Support;

use Illuminate\Http\Request;

class FrontendAppBrand
{
    /**
     * @return array{key: string, name: string, logo_url: string, home_url: string}
     */
    public static function resolve(?Request $request = null, ?string $resetUrl = null): array
    {
        $request ??= request();
        $brands = self::brands();
        $defaultKey = (string) config('frontend_apps.default', 'assistant');

        $explicit = strtolower(trim((string) $request->input('brand', '')));
        if ($explicit !== '' && isset($brands[$explicit]))
        {
            return self::present($explicit, $brands[$explicit]);
        }

        if (isset($brands['growhit']) && self::requestHostIsGrowhit($request))
        {
            return self::present('growhit', $brands['growhit']);
        }

        $candidates = array_filter([
            rtrim((string) $request->input('frontend_url', ''), '/'),
            self::originFromUrl($resetUrl),
            rtrim((string) $request->headers->get('Origin', ''), '/'),
            self::originFromUrl((string) $request->headers->get('Referer', '')),
        ]);

        foreach ($candidates as $candidate)
        {
            $key = self::keyForOrigin((string) $candidate, $brands);
            if ($key !== null)
            {
                return self::present($key, $brands[$key]);
            }
        }

        $fallback = $brands[$defaultKey] ?? reset($brands) ?: [
            'name' => (string) config('app.name', 'App'),
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [],
        ];

        return self::present($defaultKey, $fallback);
    }

    /**
     * @return list<string>
     */
    public static function allowedKeys(): array
    {
        return array_keys(self::brands());
    }

    /**
     * @return list<string>
     */
    public static function allowedOrigins(): array
    {
        $origins = [];

        foreach (self::brands() as $brand)
        {
            foreach ($brand['urls'] as $url)
            {
                $normalized = rtrim((string) $url, '/');
                if ($normalized !== '')
                {
                    $origins[] = $normalized;
                }
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * @return array<string, array{name: string, logo: string, urls: list<string|null>}>
     */
    private static function brands(): array
    {
        /** @var array<string, array{name: string, logo: string, urls: list<string|null>}> $brands */
        $brands = config('frontend_apps.brands', []);

        return is_array($brands) ? $brands : [];
    }

    /**
     * @param  array{name: string, logo: string, urls?: list<string|null>}  $brand
     * @return array{key: string, name: string, logo_url: string, home_url: string}
     */
    private static function present(string $key, array $brand): array
    {
        $home = '';
        foreach ($brand['urls'] ?? [] as $url)
        {
            $normalized = rtrim((string) $url, '/');
            if ($normalized !== '')
            {
                $home = $normalized;
                break;
            }
        }

        if ($home === '')
        {
            $home = rtrim((string) config('app.url'), '/');
        }

        $logoPath = ltrim((string) ($brand['logo'] ?? 'assets/img/branding/logo.png'), '/');

        return [
            'key' => $key,
            'name' => (string) ($brand['name'] ?? $key),
            'logo_url' => asset($logoPath),
            'home_url' => $home,
        ];
    }

    /**
     * @param  array<string, array{name: string, logo: string, urls: list<string|null>}>  $brands
     */
    private static function keyForOrigin(string $origin, array $brands): ?string
    {
        $needle = strtolower(rtrim($origin, '/'));
        if ($needle === '')
        {
            return null;
        }

        foreach ($brands as $key => $brand)
        {
            foreach ($brand['urls'] as $url)
            {
                $candidate = strtolower(rtrim((string) $url, '/'));
                if ($candidate !== '' && $candidate === $needle)
                {
                    return $key;
                }
            }
        }

        return null;
    }

    private static function originFromUrl(?string $url): string
    {
        $url = trim((string) $url);
        if ($url === '')
        {
            return '';
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host']))
        {
            return '';
        }

        $origin = $parts['scheme'].'://'.$parts['host'];
        if (! empty($parts['port']))
        {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    private static function requestHostIsGrowhit(Request $request): bool
    {
        $host = strtolower($request->getHost());

        return $host === 'growhit.net' || str_ends_with($host, '.growhit.net');
    }
}
