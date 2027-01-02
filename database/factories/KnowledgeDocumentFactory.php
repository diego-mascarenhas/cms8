<?php

namespace Database\Factories;

use App\Models\KnowledgeDocument;
use App\Models\KnowledgeSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeDocument>
 */
class KnowledgeDocumentFactory extends Factory
{
    protected $model = KnowledgeDocument::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $body = $this->faker->paragraphs(3, true);

        return [
            'knowledge_source_id' => KnowledgeSource::factory(),
            'team_id' => fn (array $attributes) => KnowledgeSource::query()->find($attributes['knowledge_source_id'])?->team_id,
            'title' => $this->faker->sentence(4),
            'body' => $body,
            'content_hash' => hash('sha256', $body),
            'metadata' => [],
        ];
    }
}
