<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AcademyChapter extends Model
{
    /** @use HasFactory<\Database\Factories\AcademyChapterFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'academy_chapters';

    protected $fillable = [
        'course_id',
        'title',
        'description',
        'order',
    ];

    protected $casts = [
        'order' => 'integer',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(AcademyCourse::class, 'course_id');
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(AcademyLesson::class, 'chapter_id')->orderBy('order');
    }

    public function getTotalDurationAttribute(): int
    {
        return (int) $this->lessons()->sum('duration_minutes');
    }

    public function getLessonsCountAttribute(): int
    {
        return $this->lessons()->count();
    }
}
