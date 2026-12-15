<?php

namespace Database\Factories;

use App\Models\MeetingReport;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeetingReport>
 */
class MeetingReportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'user_id' => fn (array $attributes): int => Team::query()->findOrFail($attributes['team_id'])->user_id,
            'title' => fake()->sentence(4),
            'kind' => 'live',
            'journal' => [
                'started' => now()->toISOString(),
                'duration' => 30,
                'speakers' => [['name' => 'Ana', 'role' => 'Host']],
                'turns' => [['speaker' => 'Ana', 'start' => 1, 'end' => 4, 'text' => fake()->sentence()]],
                'snapshots' => [],
                'warnings' => [],
                'chat' => [],
            ],
            'share_media' => false,
            'allow_comments' => false,
        ];
    }
}
