<?php

namespace Database\Factories;

use App\Models\MeetingContribution;
use App\Models\MeetingReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeetingContribution>
 */
class MeetingContributionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'meeting_report_id' => MeetingReport::factory(),
            'team_id' => fn (array $attributes): int => MeetingReport::query()->findOrFail($attributes['meeting_report_id'])->team_id,
            'user_id' => null,
            'channel' => 'public_chat',
            'author' => fake()->name(),
            'text' => fake()->sentence(),
            'occurred_at' => now(),
        ];
    }
}
