<?php

namespace App\Models;

use App\Traits\SettlesAiUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoiceRecognitionUsageLog extends Model
{
    use SettlesAiUsage;

    protected $fillable = [
        'team_id',
        'user_id',
        'source',
        'external_ref',
        'seconds',
        'recognized_at',
    ];

    protected $casts = [
        'seconds' => 'integer',
        'recognized_at' => 'datetime',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
