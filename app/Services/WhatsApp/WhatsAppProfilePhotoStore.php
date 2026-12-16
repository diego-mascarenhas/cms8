<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class WhatsAppProfilePhotoStore
{
    private const DISK = 'public';

    private const CACHE_SECONDS = 86400;

    public function relativePath(int $teamId, string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';

        return 'whatsapp/avatars/'.$teamId.'/'.$digits.'.jpg';
    }

    public function exists(int $teamId, string $phone): bool
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($digits === '')
        {
            return false;
        }

        return Storage::disk(self::DISK)->exists($this->relativePath($teamId, $digits));
    }

    public function isFresh(int $teamId, string $phone): bool
    {
        return $this->freshTimestamp($teamId, $phone) !== null;
    }

    private function freshTimestamp(int $teamId, string $phone): ?int
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($digits === '' || ! $this->exists($teamId, $digits))
        {
            return null;
        }

        $mtime = Storage::disk(self::DISK)->lastModified($this->relativePath($teamId, $digits));

        return $mtime !== false && now()->timestamp - $mtime < self::CACHE_SECONDS ? $mtime : null;
    }

    public function publicUrl(int $teamId, string $phone): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        $mtime = $this->freshTimestamp($teamId, $digits);
        if ($mtime === null)
        {
            return null;
        }

        $relative = $this->relativePath($teamId, $digits);

        return asset('storage/'.$relative).'?t='.$mtime;
    }

    private function attemptKey(int $teamId, string $digits): string
    {
        return 'wa-avatar-fetch:'.$teamId.':'.$digits;
    }

    public function shouldFetch(int $teamId, string $digits): bool
    {
        return $digits !== '' && ! Cache::has($this->attemptKey($teamId, $digits)) && ! $this->isFresh($teamId, $digits);
    }

    private function claimFetch(int $teamId, string $digits): bool
    {
        return $digits !== '' && ! $this->isFresh($teamId, $digits)
            && Cache::add($this->attemptKey($teamId, $digits), true, self::CACHE_SECONDS);
    }

    public function storeFromBase64(int $teamId, string $phone, string $base64, ?string $contentType = null): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($digits === '')
        {
            return null;
        }

        $existing = $this->publicUrl($teamId, $digits);
        if ($existing !== null)
        {
            return $existing;
        }

        $decoded = base64_decode($base64, true);
        if ($decoded === false || $decoded === '')
        {
            return null;
        }

        $mime = is_string($contentType) ? strtolower(trim(explode(';', $contentType)[0])) : '';
        if ($mime !== '' && ! str_starts_with($mime, 'image/'))
        {
            return null;
        }

        $relative = $this->relativePath($teamId, $digits);
        Storage::disk(self::DISK)->put($relative, $decoded);
        $this->publishToPublicLink($relative, $decoded);

        return $this->publicUrl($teamId, $digits);
    }

    public function storeFromUrl(int $teamId, string $phone, string $url): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if (trim($url) === '' || ! $this->claimFetch($teamId, $digits))
        {
            return null;
        }

        return $this->downloadFromUrl($teamId, $digits, $url);
    }

    private function downloadFromUrl(int $teamId, string $digits, string $url): ?string
    {
        try
        {
            $response = Http::timeout(8)->get($url);
        } catch (\Throwable)
        {
            return null;
        }

        if (! $response->successful() || $response->body() === '')
        {
            return null;
        }

        $contentType = $response->header('Content-Type');

        return $this->storeFromBase64($teamId, $digits, base64_encode($response->body()), $contentType);
    }

    private function publishToPublicLink(string $relative, string $contents): void
    {
        if (app()->environment('testing'))
        {
            return;
        }

        $link = public_path('storage');
        if (is_link($link) && ! is_dir($link))
        {
            return;
        }

        $target = public_path('storage/'.$relative);
        $directory = dirname($target);

        try
        {
            if (! File::isDirectory($directory))
            {
                File::makeDirectory($directory, 0755, true);
            }

            File::put($target, $contents);
        } catch (\Throwable)
        {
            // The bytes are already on the public disk. A broken storage link must not blank the chat list.
        }
    }

    /**
     * @param  array<int, string>  $phones
     */
    public function hydrateFromGateway(LocalWhatsAppGateway $gateway, int $teamId, array $phones): void
    {
        $batch = [];
        foreach ($phones as $phone)
        {
            $digits = preg_replace('/[^0-9]/', '', (string) $phone) ?? '';
            if (! $this->claimFetch($teamId, $digits))
            {
                continue;
            }

            $batch[] = $digits;
            if (count($batch) === 8)
            {
                break;
            }
        }

        if ($batch === [])
        {
            return;
        }

        $pictures = $gateway->fetchProfilePictures($batch);
        foreach ($pictures as $digits => $picture)
        {
            if (! is_array($picture))
            {
                continue;
            }

            $base64 = $picture['profile_pic_base64'] ?? null;
            if (is_string($base64) && $base64 !== '')
            {
                $this->storeFromBase64(
                    $teamId,
                    (string) $digits,
                    $base64,
                    is_string($picture['profile_pic_content_type'] ?? null) ? $picture['profile_pic_content_type'] : 'image/jpeg',
                );

                continue;
            }

            $url = $picture['profile_pic_url'] ?? $picture['url'] ?? null;
            if (is_string($url) && $url !== '')
            {
                $this->downloadFromUrl($teamId, (string) $digits, $url);
            }
        }
    }
}
