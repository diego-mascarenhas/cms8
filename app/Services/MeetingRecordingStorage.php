<?php

namespace App\Services;

use App\Models\MeetingReport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MeetingRecordingStorage
{
    public const DISK = 'meeting_recordings';

    private const FORMATS = [
        'audio' => ['wav' => 'audio/wav', 'webm' => 'audio/webm', 'mp4' => 'audio/mp4', 'ogg' => 'audio/ogg'],
        'video' => ['mp4' => 'video/mp4', 'webm' => 'video/webm'],
    ];

    public function configured(): bool
    {
        $config = config('filesystems.disks.'.self::DISK);

        return filled($config['endpoint']) || filled($config['api_key']);
    }

    private function api(): MeetingRecordingAdapter
    {
        return Storage::disk(self::DISK)->getAdapter();
    }

    public function checkReady(): void
    {
        $this->api()->checkReady();
    }

    public function register(MeetingReport $report, string $type, string $disk, string $mime, int $size): Media
    {
        $extension = match ($mime)
        {
            'video/webm', 'audio/webm' => 'webm',
            'video/mp4', 'audio/mp4' => 'mp4',
            'audio/ogg' => 'ogg',
            default => 'wav',
        };

        return $report->media()->create([
            'collection_name' => $type,
            'name' => $type,
            'file_name' => Str::random(40).'.'.$extension,
            'mime_type' => $mime,
            'disk' => $disk,
            'conversions_disk' => $disk,
            'size' => $size,
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);
    }

    /** The caller holds the report row lock for the entire write, including updates to the media size. */
    public function append(MeetingReport $report, string $type, string $extension, int $offset, UploadedFile $chunk): int
    {
        $bytes = $chunk->getContent();
        $end = $offset + strlen($bytes);
        abort_if($end > ($type === 'video' ? 512 : 128) * 1024 ** 2, 413);
        abort_if($type === 'video' && $report->recording_mode !== 'video', 403);
        $mime = self::FORMATS[$type][$extension] ?? null;
        abort_unless($mime && $bytes !== '', 422);
        $media = $report->getFirstMedia($type);
        $new = ! $media;
        if ($new)
        {
            abort_unless($offset === 0, 409);
            abort_unless(match ($extension)
            {
                'webm' => str_starts_with($bytes, "\x1a\x45\xdf\xa3"),
                'ogg' => str_starts_with($bytes, 'OggS'),
                'mp4' => substr($bytes, 4, 4) === 'ftyp',
                default => false,
            }, 422, 'El archivo no comienza con una cabecera de grabación válida.');
            $media = $this->register($report, $type, self::DISK, $mime, 0);
            $path = $media->getPathRelativeToRoot();
            $report->update([$type.'_path' => $path]);
        } else
        {
            $path = $media->getPathRelativeToRoot();
            abort_unless($media->disk === self::DISK && $media->mime_type === $mime && $path === $report->{$type.'_path'}, 409);
        }

        abort_if($offset > $media->size || $end < $media->size, 409);
        try
        {
            $this->api()->append($path, $offset, $bytes);
            $media->update(['size' => $end]);
        } catch (Throwable $error)
        {
            if ($new)
            {
                rescue(fn () => $this->api()->delete($path));
            }
            throw $error;
        }

        return $end;
    }

    public function response(MeetingReport $report, string $type, bool $download): Response
    {
        abort_unless(isset(self::FORMATS[$type]), 404);
        $path = $report->{$type.'_path'};
        $extension = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
        $mime = self::FORMATS[$type][$extension] ?? null;
        $media = $report->getFirstMedia($type);
        abort_unless($mime && $media && in_array($media->disk, ['local', self::DISK], true)
            && $media->getPathRelativeToRoot() === $path, 404);
        $headers = [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ];
        $disposition = $download ? 'attachment' : 'inline';
        $name = $type.'.'.$extension;
        if ($media->disk === self::DISK)
        {
            $remote = $this->api()->download($path, (string) request()->header('Range', ''));
            $headers['Accept-Ranges'] = 'bytes';
            $headers['Content-Disposition'] = "$disposition; filename=$name";
            if ($remote->status() !== 200)
            {
                $headers['Content-Range'] = $remote->header('Content-Range');
            }
            if ($remote->status() === 416)
            {
                $remote->close();

                return response('', 416, $headers);
            }
            $headers['Content-Length'] = $remote->header('Content-Length');

            return response()->stream(static function () use ($remote): void
            {
                try
                {
                    fpassthru($remote->resource());
                } finally
                {
                    $remote->close();
                }
            }, $remote->status(), $headers);
        }
        $disk = Storage::disk($media->disk);
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($path));
        abort_unless($root && $file && $file === $root.DIRECTORY_SEPARATOR.$path && is_file($file), 404);

        return response()->file($file, $headers)->setPrivate()->setContentDisposition($disposition, $name);
    }
}
