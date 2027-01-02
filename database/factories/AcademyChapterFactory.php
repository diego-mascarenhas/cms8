<?php

namespace Database\Factories;

use App\Models\AcademyChapter;
use App\Models\AcademyCourse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademyChapter>
 */
class AcademyChapterFactory extends Factory
{
    protected $model = AcademyChapter::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'course_id' => AcademyCourse::factory(),
            'title' => $this->faker->sentence(3),
            'description' => $this->faker->sentence(),
            'order' => 1,
        ];
    }
}
