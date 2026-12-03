<?php

namespace App\Support;

/**
 * Public files uploaded on production live on admin. Staging serves the same
 * database but not those files, so storage URLs must not use the staging host.
 */
class PublicStorageUrl
{
    private const STAGING_HOST = 'staging.idoneo.dev';

    private const ADMIN_ORIGIN = 'https://admin.idoneo.dev';

    public static function from(mixed $image): ?string
    {
        $image = trim((string) $image);
        if ($image === '')
        {
            return null;
        }

        if (preg_match('#^https?://#i', $image) === 1)
        {
            return self::rewriteStagingStorageHost($image);
        }

        $path = ltrim($image, '/');
        if (! str_starts_with($path, 'storage/'))
        {
            $path = 'storage/'.$path;
        }

        if (self::appHostIsStaging())
        {
            return self::ADMIN_ORIGIN.'/'.$path;
        }

        return url($path);
    }

    private static function appHostIsStaging(): bool
    {
        return parse_url((string) config('app.url'), PHP_URL_HOST) === self::STAGING_HOST;
    }

    private static function rewriteStagingStorageHost(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts))
        {
            return $url;
        }

        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '';
        if ($host !== self::STAGING_HOST || ! str_starts_with($path, '/storage/'))
        {
            return $url;
        }

        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return self::ADMIN_ORIGIN.$path.$query;
    }
}
