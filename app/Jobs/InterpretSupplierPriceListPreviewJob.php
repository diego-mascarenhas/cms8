<?php

namespace App\Jobs;

use App\Services\CommercialDocumentInterpreter;
use App\Services\SupplierPriceListImportService;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class InterpretSupplierPriceListPreviewJob
{
    use Queueable;

    public int $timeout = 300;

    public function __construct(
        public string $pollToken,
        public int $teamId,
        public string $storedPath,
        public string $originalName,
    ) {}

    public static function cacheKey(string $pollToken): string
    {
        return 'supplier-price-list-preview:'.$pollToken;
    }

    public function handle(
        CommercialDocumentInterpreter $documents,
        SupplierPriceListImportService $importer,
    ): void {
        $key = self::cacheKey($this->pollToken);
        ignore_user_abort(true);
        set_time_limit($this->timeout);
        $finished = false;

        register_shutdown_function(function () use ($key, &$finished): void
        {
            if ($finished)
            {
                return;
            }

            try
            {
                if (app()->runningUnitTests() || ! app()->bound('cache'))
                {
                    return;
                }

                $state = Cache::get($key);
                if (! is_array($state) || ($state['status'] ?? '') !== 'processing')
                {
                    return;
                }

                Cache::put($key, [
                    'status' => 'failed',
                    'team_id' => $this->teamId,
                    'message' => __('The file could not be read.'),
                ], now()->addHour());
            } catch (\Throwable)
            {
                return;
            }
        });

        $absolute = Storage::disk('local')->path($this->storedPath);
        if (! is_file($absolute))
        {
            $finished = true;
            $this->failCache($key);
            $this->forgetStoredFile();

            return;
        }

        try
        {
            $extension = strtolower(pathinfo($this->originalName, PATHINFO_EXTENSION));
            $document = in_array($extension, ['csv', 'txt'], true)
                ? $importer->previewCsv($absolute)
                : $documents->interpret($absolute, $this->originalName, $this->teamId);
        } catch (\Throwable $exception)
        {
            Log::warning('Supplier price list preview failed', [
                'team_id' => $this->teamId,
                'file' => $this->originalName,
                'error' => $exception->getMessage(),
            ]);
            $finished = true;
            $this->failCache($key, $exception instanceof \RuntimeException
                ? $exception->getMessage()
                : __('The file could not be read.'));
            $this->forgetStoredFile();

            return;
        }

        $finished = true;
        Cache::put($key, [
            'status' => 'ready',
            'team_id' => $this->teamId,
            'data' => $document,
        ], now()->addHour());
        $this->forgetStoredFile();
    }

    private function failCache(string $key, ?string $message = null): void
    {
        Cache::put($key, [
            'status' => 'failed',
            'team_id' => $this->teamId,
            'message' => $message ?: __('The file could not be read.'),
        ], now()->addHour());
    }

    private function forgetStoredFile(): void
    {
        try
        {
            Storage::disk('local')->delete($this->storedPath);
            $directory = dirname($this->storedPath);
            if ($directory !== '.' && $directory !== '')
            {
                Storage::disk('local')->deleteDirectory($directory);
            }
        } catch (\Throwable)
        {
        }
    }
}
