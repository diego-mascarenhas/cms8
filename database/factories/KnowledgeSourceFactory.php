<?php

namespace Database\Factories;

use App\Enums\KnowledgeSourceType;
use App\Models\KnowledgeSource;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeSource>
 */
class KnowledgeSourceFactory extends Factory
{
    protected $model = KnowledgeSource::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'source_type' => KnowledgeSourceType::CmsPost,
            'source_key' => (string) $this->faker->unique()->numerify('post-####'),
            'title' => $this->faker->sentence(4),
            'url' => null,
            'locale' => 'es',
            'permission' => 'team',
            'content_hash' => hash('sha256', $this->faker->paragraph()),
            'indexed_at' => now(),
        ];
    }

    public function help(): static
    {
        return $this->state(fn (): array => [
            'team_id' => null,
            'source_type' => KnowledgeSourceType::Help,
            'permission' => 'team',
        ]);
    }

    public function staff(): static
    {
        return $this->state(fn (): array => [
            'permission' => 'staff',
        ]);
    }
}
