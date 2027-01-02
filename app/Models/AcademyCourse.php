<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

class AcademyCourse extends Model
{
    /** @use HasFactory<\Database\Factories\AcademyCourseFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'academy_courses';

    protected $fillable = [
        'team_id',
        'title',
        'description',
        'long_description',
        'instructor_name',
        'instructor_title',
        'category_id',
        'skill_level',
        'students_count',
        'language',
        'has_captions',
        'thumbnail',
        'status',
        'order',
    ];

    protected $casts = [
        'has_captions' => 'boolean',
        'students_count' => 'integer',
        'order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder): void
        {
            if (auth()->check())
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class, 'language', 'code');
    }

    public function chapters(): HasMany
    {
        return $this->hasMany(AcademyChapter::class, 'course_id')->orderBy('order');
    }

    public function lessons(): HasManyThrough
    {
        return $this->hasManyThrough(AcademyLesson::class, AcademyChapter::class, 'course_id', 'chapter_id');
    }

    public function getLecturesCountAttribute(): int
    {
        return $this->lessons()->count();
    }

    public function getTotalDurationAttribute(): int
    {
        return (int) $this->lessons()->sum('duration_minutes');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }

    public function scopeForTeam(Builder $query, int $teamId): Builder
    {
        return $query->where('team_id', $teamId);
    }
}
