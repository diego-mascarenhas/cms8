<?php

declare(strict_types=1);

namespace Idoneo\Meetings;

use Closure;
use Throwable;

/** Standalone PHP-FPM endpoint. No CMS bootstrap or web-accessible storage directory. */
final class RecordingApi
{
    private const FILE_NAME = '/\A[a-zA-Z0-9]{40}\.(?:webm|mp4|ogg|wav)\z/';

    public function __construct(
        private readonly string $root,
        private readonly string $key,
        private readonly int $reserve = 2147483648,
    ) {}

    /** @return array{int, array<string, string>, string|Closure} */
    public function handle(string $method, string $authorization, array $query, string $bytes = '', string $range = ''): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $this->key) || ! hash_equals('Bearer '.$this->key, $authorization))
        {
            return $this->json(401);
        }
        if (realpath($this->root) !== $this->root || ! is_dir($this->root))
        {
            return $this->json(503);
        }
        if ($method === 'GET' && $query === [])
        {
            return $this->json($this->capacity(1), ['service' => 'meeting-recordings-v1']);
        }

        $path = $query['path'] ?? null;
        $listing = $method === 'GET' && isset($query['directory']);
        $id = $listing ? $query['directory'] : (is_string($path) ? dirname($path) : '');
        if (! is_string($id) || ! preg_match('/\A[1-9][0-9]{0,18}\z/', $id))
        {
            return $this->json(400);
        }
        $directory = $this->root.'/'.$id;
        if (is_link($directory))
        {
            return $this->json(400);
        }
        if ($listing)
        {
            $files = [];
            foreach (is_dir($directory) ? scandir($directory) : [] as $name)
            {
                if (preg_match(self::FILE_NAME, $name) && ! is_link($directory.'/'.$name) && is_file($directory.'/'.$name))
                {
                    $files[] = $id.'/'.$name;
                }
            }

            return $this->json(200, ['files' => $files]);
        }
        if ($path !== $id.'/'.basename($path) || ! preg_match(self::FILE_NAME, basename($path)))
        {
            return $this->json(400);
        }
        $file = $this->root.'/'.$path;
        if (is_link($file))
        {
            return $this->json(400);
        }
        if ($method === 'PUT')
        {
            $offset = filter_var($query['offset'] ?? null, FILTER_VALIDATE_INT);
            if ($offset === false || $offset < 0 || $bytes === '')
            {
                return $this->json(400);
            }
            if (strlen($bytes) > 786432 || $offset + strlen($bytes) > 536870912)
            {
                return $this->json(413);
            }

            return $this->append($directory, $file, $offset, $bytes);
        }
        if (! is_file($file))
        {
            return $this->json(404);
        }
        if ($method === 'DELETE')
        {
            if (! unlink($file))
            {
                return $this->json(503);
            }
            if (count(scandir($directory)) === 2)
            {
                rmdir($directory);
            }

            return $this->json(200, ['deleted' => true]);
        }
        if ($method !== 'GET')
        {
            return $this->json(405);
        }
        if (isset($query['stat']))
        {
            return $this->json(200, ['size' => filesize($file), 'modified' => filemtime($file)]);
        }

        return $this->download($file, $range);
    }

    private function capacity(int $additional): int
    {
        $free = disk_free_space($this->root);
        if ($free === false || ! is_writable($this->root))
        {
            return 503;
        }

        return $free < $this->reserve + $additional ? 507 : 200;
    }

    private function append(string $directory, string $file, int $offset, string $bytes): array
    {
        if ($offset > 0 && ! is_file($file))
        {
            return $this->json(409);
        }
        if (! is_dir($directory) && ! mkdir($directory, 0700) && ! is_dir($directory))
        {
            return $this->json(503);
        }
        $handle = fopen($file, 'c+b');
        if (! $handle)
        {
            return $this->json(503);
        }
        try
        {
            if (! flock($handle, LOCK_EX))
            {
                return $this->json(503);
            }
            $size = fstat($handle)['size'];
            $end = $offset + strlen($bytes);
            $overlap = $size - $offset;
            if ($overlap < 0 || $size > $end || fseek($handle, $offset) !== 0
                || ($overlap && stream_get_contents($handle, $overlap) !== substr($bytes, 0, $overlap)))
            {
                return $this->json(409);
            }
            if ($size < $end)
            {
                $status = $this->capacity($end - $size);
                if ($status !== 200)
                {
                    return $this->json($status);
                }
                if (fseek($handle, $size) !== 0 || fwrite($handle, substr($bytes, $overlap)) !== $end - $size || ! fflush($handle))
                {
                    return $this->json(503);
                }
            }

            return $this->json(200, ['offset' => $end]);
        } finally
        {
            fclose($handle);
        }
    }

    private function download(string $file, string $range): array
    {
        $size = filesize($file);
        $start = 0;
        $end = $size - 1;
        $headers = ['Content-Type' => 'application/octet-stream', 'Accept-Ranges' => 'bytes'];
        if ($range !== '')
        {
            $invalid = [416, ['Content-Range' => 'bytes */'.$size], ''];
            if (! preg_match('/\Abytes=(\d{0,18})-(\d{0,18})\z/', $range, $match))
            {
                return $invalid;
            }
            if ($match[1] === '')
            {
                $start = max(0, $size - (int) $match[2]);
            } else
            {
                $start = (int) $match[1];
                $end = $match[2] === '' ? $end : min($end, (int) $match[2]);
            }
            if ($start > $end)
            {
                return $invalid;
            }
            $headers['Content-Range'] = "bytes $start-$end/$size";
        }
        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;
        $stream = fopen($file, 'rb');
        if (! $stream)
        {
            return $this->json(503);
        }

        return [$range === '' ? 200 : 206, $headers, static function ($output) use ($stream, $length, $start): void
        {
            stream_copy_to_stream($stream, $output, $length, $start);
            fclose($stream);
        }];
    }

    private function json(int $status, array $data = []): array
    {
        return [$status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR)];
    }
}

if (($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)
{
    umask(0077);
    ini_set('display_errors', '0');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    try
    {
        $api = new RecordingApi('/srv/bifrost/recordings', trim((string) file_get_contents('/etc/meeting-recordings.key')));
        [$status, $headers, $body] = $api->handle(
            $_SERVER['REQUEST_METHOD'],
            $_SERVER['HTTP_AUTHORIZATION'] ?? '',
            $_GET,
            (string) file_get_contents('php://input', false, null, 0, 786433),
            $_SERVER['HTTP_RANGE'] ?? '',
        );
        http_response_code($status);
        foreach ($headers as $name => $value)
        {
            header($name.': '.$value);
        }
        if ($body instanceof Closure)
        {
            $body(fopen('php://output', 'wb'));
        } else
        {
            echo $body;
        }
    } catch (Throwable)
    {
        http_response_code(503);
    }
}
