<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistantToolInvocation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'team_id',
        'user_id',
        'tool_name',
        'success',
        'error_snippet',
        'duration_ms',
        'created_at',
    ];

    protected $casts = [
        'success' => 'boolean',
        'duration_ms' => 'integer',
        'created_at' => 'datetime',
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
