<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AcademyLesson extends Model
{
    /** @use HasFactory<\Database\Factories\AcademyLessonFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'academy_lessons';

    protected $fillable = [
        'chapter_id',
        'title',
        'description',
        'video_url',
        'video_path',
        'video_filename',
        'video_poster',
        'duration_minutes',
        'order',
        'status',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'order' => 'integer',
    ];

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(AcademyChapter::class, 'chapter_id');
    }

    public function userProgress(): HasMany
    {
        return $this->hasMany(AcademyUserProgress::class, 'lesson_id');
    }

    public function isCompletedByUser(int $userId): bool
    {
        return $this->userProgress()
            ->where('user_id', $userId)
            ->where('completed', true)
            ->exists();
    }

    public function getFullVideoUrlAttribute(): ?string
    {
        if ($this->video_url)
        {
            return $this->video_url;
        }

        if ($this->video_path && $this->chapter)
        {
            $course = $this->chapter->course;
            if ($course && $course->team_id)
            {
                $teamHash = Team::generateTeamHash($course->team_id);

                return asset("storage/academy/{$teamHash}/videos/{$this->video_path}");
            }
        }

        return null;
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }
}
