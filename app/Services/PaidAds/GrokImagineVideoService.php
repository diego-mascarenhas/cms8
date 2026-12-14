<?php

namespace App\Services\PaidAds;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

class GrokImagineVideoService
{
    private const ENDPOINT = 'https://api.x.ai/v1/videos';

    public static function available(): bool
    {
        return filled(config('ai.providers.xai.key'));
    }

    public function start(string $imagePath, string $visual): string
    {
        $image = file_get_contents($imagePath);
        $mime = $image ? (getimagesizefromstring($image)['mime'] ?? null) : null;
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true))
        {
            throw new RuntimeException('Invalid motion source image.');
        }

        $response = $this->client()->post(self::ENDPOINT.'/generations', [
            'model' => 'grok-imagine-video-1.5',
            'image' => ['url' => 'data:'.$mime.';base64,'.base64_encode($image)],
            'duration' => 5,
            'resolution' => '720p',
            'prompt' => 'Animate this shot with subtle natural movement and a gentle camera push. '
                .'Keep the subject and composition stable, the lower third clear, and do not add text, logos or cuts. '
                .'Scene: '.$visual,
        ]);
        $id = $response->json('request_id');
        if (! $response->successful() || ! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $id))
        {
            throw new RuntimeException('Grok Imagine rejected the scene (HTTP '.$response->status().').');
        }

        return $id;
    }

    public function downloadWhenReady(string $id, string $path, int $deadline): void
    {
        while (now()->getTimestamp() < $deadline)
        {
            $response = $this->client()->get(self::ENDPOINT.'/'.$id);
            $status = $response->json('status');
            if ($response->successful() && $status === 'pending')
            {
                Sleep::for(5)->seconds();

                continue;
            }

            $url = $response->json('video.url');
            if (! $response->successful() || $status !== 'done' || $response->json('video.respect_moderation') === false
                || ! is_string($url) || ! str_starts_with($url, 'https://vidgen.x.ai/'))
            {
                throw new RuntimeException('Grok Imagine did not return an approved video (HTTP '.$response->status().').');
            }

            $download = Http::withoutRedirecting()->timeout(30)->sink($path)->get($url);
            if (! $download->successful() || file_get_contents($path, false, null, 4, 4) !== 'ftyp')
            {
                throw new RuntimeException('Invalid Grok Imagine clip.');
            }

            return;
        }

        throw new RuntimeException('Grok Imagine timed out.');
    }

    private function client(): PendingRequest
    {
        if (! self::available())
        {
            throw new RuntimeException('Grok Imagine is not configured.');
        }

        return Http::acceptJson()->withToken(config('ai.providers.xai.key'))->withoutRedirecting()->timeout(30);
    }
}
