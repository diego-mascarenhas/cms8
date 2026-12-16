<?php

namespace Database\Factories;

use App\Models\ReviewItem;
use App\Models\ServiceSync;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewItem>
 */
class ReviewItemFactory extends Factory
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
            'creator_id' => fn (array $attributes): int => Team::findOrFail($attributes['team_id'])->user_id,
            'responsible_id' => fn (array $attributes): int => $attributes['creator_id'],
            'reviewable_type' => ServiceSync::class,
            'reviewable_id' => fn (array $attributes): int => ServiceSync::query()->create([
                'team_id' => $attributes['team_id'],
                'stripe_id' => 'sub_'.fake()->uuid(),
                'status' => 'active',
                'plan_name' => fake()->words(3, true),
            ])->id,
            'note' => fake()->sentence(),
        ];
    }
}
