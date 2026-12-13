<?php

namespace App\Models;

use App\Enums\ReviewTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ReviewItem extends Model
{
    /** @use HasFactory<\Database\Factories\ReviewItemFactory> */
    use HasFactory;

    public const STATUSES = ['pending' => 'Pendiente', 'in_progress' => 'En revisión', 'resolved' => 'Resuelto'];

    public const PRIORITIES = ['normal' => 'Normal', 'high' => 'Alta', 'urgent' => 'Urgente'];

    protected $attributes = ['status' => 'pending', 'priority' => 'normal', 'shared' => false];

    protected $fillable = ['note', 'priority', 'status', 'shared', 'responsible_id', 'remind_at'];

    protected $casts = [
        'shared' => 'boolean',
        'remind_at' => 'datetime',
        'alert_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function reviewable(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ReviewComment::class)->orderBy('id');
    }

    public function scopePinnedBy(Builder $query, User $user): Builder
    {
        return $query->where('team_id', $user->currentTeam->id)
            ->where('creator_id', $user->id)
            ->where('status', '!=', 'resolved');
    }

    public function scopeForViewer(Builder $query, User $user): Builder
    {
        $teamId = (int) $user->currentTeam->id;
        $models = collect(ReviewTarget::cases())
            ->filter(fn (ReviewTarget $target): bool => $target->availableTo($user))
            ->map(fn (ReviewTarget $target): string => $target->model())
            ->values()->all();

        return $query->where('team_id', $teamId)
            ->where(function (Builder $items) use ($user): void
            {
                $items->where('creator_id', $user->id)->orWhere('shared', true);
            })
            ->whereHasMorph('reviewable', $models, function (Builder $target) use ($teamId): void
            {
                ReviewTarget::constrainToTeam($target, $teamId);
            });
    }

    public function editableBy(User $user): bool
    {
        return (int) $this->creator_id === $user->id || (int) $this->responsible_id === $user->id;
    }

    public function hasAlertFor(User $user): bool
    {
        $recipientId = $this->status === 'resolved' ? $this->creator_id : $this->responsible_id;

        return (int) $recipientId === $user->id && $this->alert_at?->lte(now());
    }
}
