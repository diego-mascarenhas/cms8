<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;

/** Private, append-only objects. The only directories are the numeric media IDs. */
final class MeetingRecordingAdapter implements FilesystemAdapter
{
    private const BLOCK_SIZE = 768 * 1024;

    public function __construct(private readonly string $endpoint, private readonly string $key) {}

    private function request(string $method, array $query = [], array $options = [], array $expected = [200]): Response
    {
        abort_unless(
            filter_var($this->endpoint, FILTER_VALIDATE_URL) && str_starts_with($this->endpoint, 'https://')
            && ! strpbrk($this->endpoint, '?#@') && preg_match('/\A[a-f0-9]{64}\z/', $this->key),
            503,
            'Falta configurar la API de grabaciones.',
        );
        try
        {
            $response = Http::withToken($this->key)->withoutRedirecting()->connectTimeout(4)->timeout(15)
                ->send($method, $this->endpoint, ['query' => $query] + $options);
        } catch (ConnectionException)
        {
            abort(503, 'No se pudo conectar al almacenamiento de grabaciones.');
        }
        if (! in_array($response->status(), $expected, true))
        {
            $response->close();
            abort(match ($response->status())
            {
                404, 409, 413, 507 => $response->status(),
                default => 503,
            }, 'No se pudo completar la operación de almacenamiento.');
        }

        return $response;
    }

    public function checkReady(): void
    {
        abort_unless($this->request('GET')->json('service') === 'meeting-recordings-v1', 503);
    }

    public function append(string $path, int $offset, string $bytes): void
    {
        $response = $this->request('PUT', compact('path', 'offset'), [
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'body' => $bytes,
        ]);
        abort_unless($response->json('offset') === $offset + strlen($bytes), 502);
    }

    public function download(string $path, string $range = ''): Response
    {
        $response = $this->request('GET', compact('path'), [
            'headers' => $range === '' ? [] : ['Range' => $range],
            'stream' => true, 'read_timeout' => 30,
        ], $range === '' ? [200] : [206, 416]);
        abort_unless($response->status() === 416 || ($response->header('Content-Type') === 'application/octet-stream'
            && ctype_digit($response->header('Content-Length'))), 502);

        return $response;
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->setVisibility($path, $config->get('visibility', 'private'));
        $offset = 0;
        while (! feof($contents))
        {
            $bytes = fread($contents, self::BLOCK_SIZE);
            if ($bytes === false || ($bytes === '' && ! feof($contents)))
            {
                throw UnableToWriteFile::atLocation($path);
            }
            if ($bytes !== '')
            {
                $this->append($path, $offset, $bytes);
                $offset += strlen($bytes);
            }
        }
        if ($offset === 0)
        {
            throw UnableToWriteFile::atLocation($path);
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->setVisibility($path, $config->get('visibility', 'private'));
        for ($offset = 0; $offset < strlen($contents); $offset += self::BLOCK_SIZE)
        {
            $this->append($path, $offset, substr($contents, $offset, self::BLOCK_SIZE));
        }
        if ($contents === '')
        {
            throw UnableToWriteFile::atLocation($path);
        }
    }

    public function read(string $path): string
    {
        return $this->download($path)->body();
    }

    /** @return resource */
    public function readStream(string $path): mixed
    {
        return $this->download($path)->resource();
    }

    public function delete(string $path): void
    {
        $this->request('DELETE', compact('path'), [], [200, 404]);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $directory = trim($path, '/');
        if (! ctype_digit($directory))
        {
            return;
        }
        $files = $this->request('GET', compact('directory'))->json('files');
        abort_unless(is_array($files), 502);
        foreach ($files as $file)
        {
            abort_unless(is_string($file) && dirname($file) === $directory, 502);
            yield new FileAttributes($file, visibility: 'private');
        }
    }

    public function directoryExists(string $path): bool
    {
        foreach ($this->listContents($path, false) as $file)
        {
            return true;
        }

        return false;
    }

    public function deleteDirectory(string $path): void
    {
        foreach ($this->listContents($path, false) as $file)
        {
            $this->delete($file->path());
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Directories are created on first write and removed with their last recording.
    }

    public function fileExists(string $path): bool
    {
        return $this->request('GET', ['path' => $path, 'stat' => 1], [], [200, 404])->ok();
    }

    public function fileSize(string $path): FileAttributes
    {
        $data = $this->request('GET', ['path' => $path, 'stat' => 1])->json();

        return new FileAttributes($path, $data['size'], 'private', $data['modified'], 'application/octet-stream');
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->fileSize($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->fileSize($path);
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, visibility: 'private');
    }

    public function setVisibility(string $path, string $visibility): void
    {
        if ($visibility !== 'private')
        {
            throw UnableToSetVisibility::atLocation($path);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw UnableToCopyFile::fromLocationTo($source, $destination);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw UnableToMoveFile::fromLocationTo($source, $destination);
    }
}
