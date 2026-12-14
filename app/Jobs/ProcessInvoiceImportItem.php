<?php

namespace App\Jobs;

use App\Models\InvoiceImportItem;
use App\Services\InvoiceImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessInvoiceImportItem implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $itemId) {}

    public function handle(InvoiceImportService $imports): void
    {
        $item = InvoiceImportItem::query()->find($this->itemId);
        if (! $item)
        {
            return;
        }

        $imports->processItem($item);
    }

    public function failed(?Throwable $error): void
    {
        $item = InvoiceImportItem::query()->find($this->itemId);
        if (! $item)
        {
            return;
        }

        if (! in_array($item->status, [
            InvoiceImportItem::STATUS_QUEUED,
            InvoiceImportItem::STATUS_PROCESSING,
        ], true))
        {
            return;
        }

        $item->update([
            'status' => InvoiceImportItem::STATUS_FAILED,
            'error' => $error ? mb_substr($error->getMessage(), 0, 1000) : 'Falló el procesamiento.',
            'processed_at' => now(),
        ]);

        $import = $item->import;
        if ($import)
        {
            app(InvoiceImportService::class)->recount($import);
        }
    }
}
