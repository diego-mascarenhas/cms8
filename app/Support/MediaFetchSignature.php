<?php

namespace App\Support;

use Illuminate\Http\Request;

class MediaFetchSignature
{
    public static function sign(int $communicationId, int $mediaId, int $expires): string
    {
        return hash_hmac('sha256', $communicationId.'.'.$mediaId.'.'.$expires, (string) config('app.key'));
    }

    public static function url(string $origin, int $communicationId, int $mediaId): string
    {
        $expires = now()->addMinutes(5)->getTimestamp();
        $signature = self::sign($communicationId, $mediaId, $expires);

        return rtrim($origin, '/').'/api/communications/'.$communicationId.'/attachments/'.$mediaId
            .'?expires='.$expires.'&signature='.$signature;
    }

    public static function matches(Request $request): bool
    {
        $communicationId = $request->route('id');
        $mediaId = $request->route('media');
        $expires = $request->query('expires');
        $signature = $request->query('signature');

        if (! is_numeric($communicationId) || ! is_numeric($mediaId) || ! is_numeric($expires) || ! is_string($signature) || $signature === '')
        {
            return false;
        }

        if ((int) $expires < now()->getTimestamp())
        {
            return false;
        }

        $expected = self::sign((int) $communicationId, (int) $mediaId, (int) $expires);

        return hash_equals($expected, $signature);
    }
}
