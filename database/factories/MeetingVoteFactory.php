<?php

namespace Database\Factories;

use App\Models\MeetingReport;
use App\Models\MeetingVote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeetingVote>
 */
class MeetingVoteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'meeting_report_id' => MeetingReport::factory()->state(['allow_votes' => true]),
            'team_id' => fn (array $attributes): int => MeetingReport::query()->findOrFail($attributes['meeting_report_id'])->team_id,
            'user_id' => fn (array $attributes): int => MeetingReport::query()->findOrFail($attributes['meeting_report_id'])->user_id,
            'topic' => 'Presupuesto',
            'point' => 'Aprobar el presupuesto',
            'target' => fn (array $attributes): string => hash('sha256', $attributes['meeting_report_id']."\0".$attributes['topic']."\0".$attributes['point']),
            'vote' => fake()->randomElement(array_keys(MeetingVote::OPTIONS)),
        ];
    }
}
