<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class MeetingReport extends Model implements HasMedia
{
    /** @use HasFactory<\Database\Factories\MeetingReportFactory> */
    use HasFactory;

    use InteractsWithMedia;

    protected $fillable = [
        'team_id', 'user_id', 'title', 'kind', 'journal', 'audio_path', 'video_path',
        'public_token', 'password_hash', 'expires_at', 'share_media', 'allow_comments',
        'calendar_event_id', 'discussion', 'allow_votes',
    ];

    protected $hidden = ['audio_path', 'video_path', 'public_token', 'password_hash', 'discussion', 'votes'];

    protected $casts = [
        'journal' => 'array',
        'expires_at' => 'datetime',
        'share_media' => 'boolean',
        'allow_comments' => 'boolean',
        'allow_votes' => 'boolean',
        'discussion' => 'array',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contributions(): HasMany
    {
        return $this->hasMany(MeetingContribution::class);
    }

    public function calendarEvent(): BelongsTo
    {
        return $this->belongsTo(CalendarEvent::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(MeetingVote::class);
    }

    public function canVote(?User $user): bool
    {
        if (! $this->allow_votes || $this->kind !== 'live' || ! $user?->email_verified_at)
        {
            return false;
        }

        if ($this->team && $user->belongsToTeam($this->team))
        {
            return true;
        }

        return $this->calendar_event_id && CalendarEvent::withoutGlobalScopes(['team', Scopes\HideFromActingTeamClients::class])
            ->whereKey($this->calendar_event_id)->where('team_id', $this->team_id)
            ->whereHas('guests', fn (Builder $query): Builder => $query->withoutGlobalScopes(['team', 'ownership'])
                ->where('contacts.team_id', $this->team_id)->whereRaw('LOWER(contacts.email) = ?', [strtolower($user->email)]))
            ->exists();
    }

    public function currentSummary(): ?array
    {
        $snapshots = collect($this->journal['snapshots'])->sortBy('received');

        return $snapshots->last(fn (array $snapshot): bool => $snapshot['final']) ?? $snapshots->last();
    }

    /**
     * Only published wording is selectable. Snapshot indexes change on re-synthesis.
     *
     * @return array<string, array{topic: string, point: ?string}>
     */
    public function feedbackTargets(): array
    {
        $summary = $this->currentSummary();
        if (! $summary || $this->kind !== 'live')
        {
            return [];
        }

        $targets = [];
        $add = function (string $topic, ?string $point = null) use (&$targets): void
        {
            $key = hash('sha256', $this->id."\0".$topic."\0".$point);
            $targets[$key] = compact('topic', 'point');
        };
        $grouped = [];
        foreach ($summary['topics'] ?? [] as $topic)
        {
            $add($topic['title']);
            foreach ($topic['items'] as $item)
            {
                $add($topic['title'], $item['text']);
                $grouped[$item['text']] = true;
            }
        }
        $title = trim($summary['topic']) ?: 'Otros puntos';
        if (! $targets && trim($summary['topic']) !== '')
        {
            $add($title);
        }
        foreach ($summary['items'] as $item)
        {
            if (! isset($grouped[$item['text']]))
            {
                $add($title, $item['text']);
            }
        }

        return $targets;
    }
}
