<?php

namespace App\Models;

use App\Enums\MeetingTranscriptStatus;
use App\Traits\SettlesAiUsage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class MeetingTranscript extends Model implements HasMedia
{
    use InteractsWithMedia;
    use SettlesAiUsage;

    protected $fillable = [
        'team_id',
        'user_id',
        'title',
        'external_ref',
        'participants',
        'original_filename',
        'audio_path',
        'discard_audio_after_transcription',
        'language',
        'status',
        'transcript',
        'turns',
        'summary',
        'public_token',
        'calendar_event_id',
        'error',
    ];

    protected $casts = [
        'status' => MeetingTranscriptStatus::class,
        'turns' => 'array',
        'summary' => 'array',
        'participants' => 'array',
        'discard_audio_after_transcription' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check() && auth()->user()->currentTeam)
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });

        static::created(function (MeetingTranscript $meeting): void
        {
            $meeting->registerAudioMedia();
        });

        static::deleting(function (MeetingTranscript $meeting): void
        {
            $meeting->media()->delete();
        });
    }

    public function registerMediaCollections(): void
    {
        $this
            ->addMediaCollection('audio')
            ->singleFile()
            ->useDisk('local');
    }

    public function registerAudioMedia(): void
    {
        $path = (string) $this->audio_path;
        if ($path === '' || ! Storage::disk('local')->exists($path) || $this->getFirstMedia('audio'))
        {
            return;
        }

        $filename = $this->original_filename !== '' ? $this->original_filename : basename($path);

        $this->media()->create([
            'uuid' => (string) Str::uuid(),
            'collection_name' => 'audio',
            'name' => pathinfo($filename, PATHINFO_FILENAME) ?: 'audio',
            'file_name' => basename($path),
            'mime_type' => Storage::disk('local')->mimeType($path) ?: 'application/octet-stream',
            'disk' => 'local',
            'conversions_disk' => 'local',
            'size' => Storage::disk('local')->size($path),
            'manipulations' => [],
            'custom_properties' => ['path' => $path],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);

        $this->unsetRelation('media');
    }

    public function discardLocalAudioKeepingStorageSize(): void
    {
        $path = (string) $this->audio_path;
        if ($path === '')
        {
            return;
        }

        $this->registerAudioMedia();
        Storage::disk('local')->delete($path);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function calendarEvent(): BelongsTo
    {
        return $this->belongsTo(CalendarEvent::class);
    }

    public function billedAudioSeconds(): int
    {
        $end = 0.0;

        foreach ($this->turns ?? [] as $turn)
        {
            if (! is_array($turn))
            {
                continue;
            }

            $end = max($end, (float) ($turn['end_seconds'] ?? 0));
        }

        return (int) ceil($end);
    }

    public function publicToken(): string
    {
        if (is_string($this->public_token) && $this->public_token !== '')
        {
            return $this->public_token;
        }

        $token = Str::random(40);
        $this->forceFill(['public_token' => $token])->save();

        return $token;
    }
}
