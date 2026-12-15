<?php

namespace App\Models;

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
    ];

    protected $hidden = ['audio_path', 'video_path', 'public_token', 'password_hash'];

    protected $casts = [
        'journal' => 'array',
        'expires_at' => 'datetime',
        'share_media' => 'boolean',
        'allow_comments' => 'boolean',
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
}
