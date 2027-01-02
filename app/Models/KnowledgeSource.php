<?php

namespace App\Models;

use App\Enums\KnowledgeSourceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KnowledgeSource extends Model
{
    /** @use HasFactory<\Database\Factories\KnowledgeSourceFactory> */
    use HasFactory;

    protected $fillable = [
        'team_id',
        'source_type',
        'source_key',
        'title',
        'url',
        'locale',
        'permission',
        'content_hash',
        'indexed_at',
    ];

    protected $casts = [
        'source_type' => KnowledgeSourceType::class,
        'indexed_at' => 'datetime',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(KnowledgeDocument::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class);
    }

    /**
     * Platform help (team_id null) plus the given team's sources.
     */
    public function scopeVisibleToTeam(Builder $query, int $teamId): Builder
    {
        return $query->where(function (Builder $inner) use ($teamId): void
        {
            $inner->where('team_id', $teamId)->orWhereNull('team_id');
        });
    }
}
