<?php

namespace Database\Factories;

use App\Models\Message;
use App\Models\MessageVersion;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MessageVersion>
 */
class MessageVersionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'version' => 1,
            'subject' => fake()->sentence(),
            'mail_html' => '<p>'.fake()->sentence().'</p>',
            'message_id' => fn (array $attributes): int => Message::query()->create([
                'team_id' => $attributes['team_id'],
                'type_id' => 1,
                'name' => $attributes['subject'],
                'text' => fake()->sentence(),
                'mail_html' => $attributes['mail_html'],
            ])->id,
        ];
    }
}
