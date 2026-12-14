<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Ticket extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = [
        'team_id',
        'user_id',
        'subject',
        'description',
        'status',
        'priority',
        'assigned_to',
        'closed_at',
        'last_response_at',
    ];

    protected $casts = [
        'closed_at' => 'datetime',
        'last_response_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check())
            {
                $teamId = optional(auth()->user()->currentTeam)->id
                    ?? auth()->user()->teams()->value('teams.id');
                if ($teamId)
                {
                    $builder->where('team_id', $teamId);
                }
            }
        });
    }

    public function scopeForApiViewer(Builder $query, Team $team, User $user): Builder
    {
        $query->where('team_id', $team->id);
        if ($user->currentAccessToken()?->name === 'Revision Alpha Portal')
        {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function ownerContact(): ?Contact
    {
        $user = $this->user;
        if ($user === null || $this->team_id === null)
        {
            return null;
        }

        $email = strtolower(trim((string) $user->email));

        return Contact::withoutGlobalScope('ownership')
            ->where('team_id', $this->team_id)
            ->where(function (Builder $query) use ($user, $email): void
            {
                $query->where('user_id', $user->id);
                if ($email !== '')
                {
                    $query->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->first();
    }

    public function ownerEnterprise(?Contact $contact = null): ?Enterprise
    {
        $contact ??= $this->ownerContact();
        if ($contact === null)
        {
            return null;
        }

        if ($contact->current_enterprise_id)
        {
            $current = Enterprise::withoutGlobalScopes()
                ->where('team_id', $this->team_id)
                ->whereKey($contact->current_enterprise_id)
                ->first();
            if ($current instanceof Enterprise)
            {
                return $current;
            }
        }

        return $contact->enterprises()
            ->withoutGlobalScopes()
            ->where('enterprises.team_id', $this->team_id)
            ->first();
    }

    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function responses()
    {
        return $this->hasMany(TicketResponse::class)->orderBy('created_at', 'asc');
    }

    public function rating()
    {
        return $this->hasOne(TicketRating::class);
    }

    public function isOpen(): bool
    {
        return $this->status !== 'closed';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public function getStatusLabelAttribute(): string
    {
        $key = 'tickets.status_'.$this->status;

        return __($key) !== $key ? __($key) : ucfirst($this->status);
    }

    public function getPriorityLabelAttribute(): string
    {
        $key = 'tickets.priority_'.$this->priority;

        return __($key) !== $key ? __($key) : ucfirst($this->priority);
    }

    public function getStatusColorAttribute(): string
    {
        return match ($this->status)
        {
            'open' => 'warning',
            'in_progress' => 'primary',
            'waiting_client' => 'info',
            'closed' => 'success',
            default => 'secondary',
        };
    }

    public function getPriorityColorAttribute(): string
    {
        return match ($this->priority)
        {
            'low' => 'secondary',
            'medium' => 'primary',
            'high' => 'warning',
            'urgent' => 'danger',
            default => 'secondary',
        };
    }

    /**
     * Same open ticket posted again in a short window (double click or a retry after the client could not see it).
     */
    public static function recentOpenMatch(int $teamId, int $userId, string $subject, string $description): ?self
    {
        return static::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->where('subject', $subject)
            ->where('description', $description)
            ->where('status', 'open')
            ->where('created_at', '>=', now()->subMinutes(10))
            ->orderByDesc('id')
            ->first();
    }

    public function updateLastResponse(): void
    {
        $this->update(['last_response_at' => now()]);
    }

    public function getHoursSinceLastResponseAttribute(): float
    {
        $reference = $this->last_response_at ?? $this->created_at;

        return round($reference->diffInMinutes(now()) / 60, 1);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')
            ->acceptsMimeTypes([
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
                'application/pdf',
                'application/zip',
                'text/plain',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ]);
    }
}
