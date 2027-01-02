<?php

namespace Database\Factories;

use App\Models\AcademyChapter;
use App\Models\AcademyLesson;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademyLesson>
 */
class AcademyLessonFactory extends Factory
{
    protected $model = AcademyLesson::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'chapter_id' => AcademyChapter::factory(),
            'title' => $this->faker->sentence(4),
            'description' => $this->faker->sentence(),
            'video_url' => 'https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-576p.mp4',
            'video_path' => null,
            'video_poster' => null,
            'duration_minutes' => 5,
            'order' => 1,
            'status' => 'published',
        ];
    }
}
