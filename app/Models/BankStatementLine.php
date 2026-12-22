<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankStatementLine extends Model
{
    protected $fillable = [
        'bank_statement_id',
        'payment_account_id',
        'external_id',
        'reference',
        'occurred_at',
        'amount',
        'currency',
        'payer_name',
        'payer_id_type',
        'payer_id_number',
        'description',
        'payment_sync_id',
        'payment_id',
        'match_status',
        'reconcile_dismissed_at',
        'suggestion_processed_at',
        'suggestion_payload',
        'raw',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'amount' => 'decimal:2',
        'reconcile_dismissed_at' => 'datetime',
        'suggestion_processed_at' => 'datetime',
        'suggestion_payload' => 'array',
        'raw' => 'array',
    ];

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function paymentSync(): BelongsTo
    {
        return $this->belongsTo(PaymentSync::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isDismissed(): bool
    {
        return $this->reconcile_dismissed_at !== null;
    }

    public function hasStoredSuggestion(): bool
    {
        return $this->suggestion_processed_at !== null && is_array($this->suggestion_payload);
    }

    public function markDismissed(): void
    {
        $this->forceFill(['reconcile_dismissed_at' => now()])->save();
    }
}
