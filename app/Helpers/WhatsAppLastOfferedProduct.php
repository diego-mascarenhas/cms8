<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Cache;

/**
 * Remembers the last single product shown to a WhatsApp shopper so "agregame 2" can add it.
 */
class WhatsAppLastOfferedProduct
{
    private const TTL_SECONDS = 7200;

    public static function remember(string $phone, int $teamId, int $productId): void
    {
        $key = self::cacheKey($phone, $teamId);
        if ($key === null || $productId < 1)
        {
            return;
        }

        Cache::put($key, $productId, self::TTL_SECONDS);
    }

    /**
     * Remember only when the catalog search had a single match. Several hits would guess wrong.
     *
     * @param  iterable<int|object>  $productIds
     */
    public static function rememberIfSingle(string $phone, int $teamId, iterable $productIds): void
    {
        $ids = [];
        foreach ($productIds as $item)
        {
            $id = is_object($item) ? (int) ($item->id ?? 0) : (int) $item;
            if ($id > 0)
            {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));
        if (count($ids) === 1)
        {
            self::remember($phone, $teamId, $ids[0]);

            return;
        }

        self::forget($phone, $teamId);
    }

    public static function id(string $phone, int $teamId): ?int
    {
        $key = self::cacheKey($phone, $teamId);
        if ($key === null)
        {
            return null;
        }

        $id = Cache::get($key);

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    public static function forget(string $phone, int $teamId): void
    {
        $key = self::cacheKey($phone, $teamId);
        if ($key !== null)
        {
            Cache::forget($key);
        }
    }

    public static function rememberSubject(string $subject, int $teamId, int $productId): void
    {
        if (! str_contains($subject, ':'))
        {
            self::remember($subject, $teamId, $productId);

            return;
        }

        $key = self::subjectCacheKey($subject, $teamId);
        if ($key === null || $productId < 1)
        {
            return;
        }

        Cache::put($key, $productId, self::TTL_SECONDS);
    }

    /**
     * @param  iterable<int|object>  $productIds
     */
    public static function rememberIfSingleSubject(string $subject, int $teamId, iterable $productIds): void
    {
        if (! str_contains($subject, ':'))
        {
            self::rememberIfSingle($subject, $teamId, $productIds);

            return;
        }

        $ids = [];
        foreach ($productIds as $item)
        {
            $id = is_object($item) ? (int) ($item->id ?? 0) : (int) $item;
            if ($id > 0)
            {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));
        if (count($ids) === 1)
        {
            self::rememberSubject($subject, $teamId, $ids[0]);

            return;
        }

        self::forgetSubject($subject, $teamId);
    }

    public static function idSubject(string $subject, int $teamId): ?int
    {
        if (! str_contains($subject, ':'))
        {
            return self::id($subject, $teamId);
        }

        $key = self::subjectCacheKey($subject, $teamId);
        if ($key === null)
        {
            return null;
        }

        $id = Cache::get($key);

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    public static function forgetSubject(string $subject, int $teamId): void
    {
        if (! str_contains($subject, ':'))
        {
            self::forget($subject, $teamId);

            return;
        }

        $key = self::subjectCacheKey($subject, $teamId);
        if ($key !== null)
        {
            Cache::forget($key);
        }
    }

    private static function subjectCacheKey(string $subject, int $teamId): ?string
    {
        $subject = trim($subject);
        if ($subject === '' || $teamId < 1)
        {
            return null;
        }

        return 'whatsapp_last_offered_product:'.$teamId.':'.sha1($subject);
    }

    private static function cacheKey(string $phone, int $teamId): ?string
    {
        $session = WhatsAppCartSessionKey::fromPhone($phone);
        if ($session === '' || $teamId < 1)
        {
            return null;
        }

        return 'whatsapp_last_offered_product:'.$teamId.':'.$session;
    }
}
