<?php

namespace Database\Factories;

use App\Models\AcademyLesson;
use App\Models\AcademyUserProgress;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademyUserProgress>
 */
class AcademyUserProgressFactory extends Factory
{
    protected $model = AcademyUserProgress::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'lesson_id' => AcademyLesson::factory(),
            'completed' => false,
            'completed_at' => null,
            'watch_time_seconds' => 0,
        ];
    }
}
