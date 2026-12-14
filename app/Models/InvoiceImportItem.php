<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceImportItem extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const STATUS_COMMITTED = 'committed';

    public const STATUS_DISCARDED = 'discarded';

    protected $fillable = [
        'import_id',
        'team_id',
        'original_name',
        'disk',
        'path',
        'mime',
        'size',
        'status',
        'invoice_id',
        'extraction',
        'error',
        'processed_at',
    ];

    protected $casts = [
        'extraction' => 'array',
        'processed_at' => 'datetime',
        'size' => 'integer',
    ];

    public function import(): BelongsTo
    {
        return $this->belongsTo(InvoiceImport::class, 'import_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
