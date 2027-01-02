<?php

namespace Database\Factories;

use App\Models\AcademyCourse;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademyCourse>
 */
class AcademyCourseFactory extends Factory
{
    protected $model = AcademyCourse::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'title' => $this->faker->sentence(4),
            'description' => $this->faker->paragraph(),
            'long_description' => $this->faker->paragraphs(2, true),
            'instructor_name' => $this->faker->name(),
            'instructor_title' => $this->faker->jobTitle(),
            'category_id' => null,
            'skill_level' => 'All Levels',
            'students_count' => 0,
            'language' => 'es',
            'has_captions' => false,
            'thumbnail' => null,
            'status' => 'published',
            'order' => 1,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (): array => [
            'status' => 'draft',
        ]);
    }
}
