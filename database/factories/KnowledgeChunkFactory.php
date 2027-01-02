<?php

namespace Database\Factories;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeChunk>
 */
class KnowledgeChunkFactory extends Factory
{
    protected $model = KnowledgeChunk::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $content = $this->faker->paragraph();

        return [
            'knowledge_document_id' => KnowledgeDocument::factory(),
            'knowledge_source_id' => fn (array $attributes) => KnowledgeDocument::query()->find($attributes['knowledge_document_id'])?->knowledge_source_id,
            'team_id' => fn (array $attributes) => KnowledgeDocument::query()->find($attributes['knowledge_document_id'])?->team_id,
            'position' => 0,
            'content' => $content,
            'embedding' => json_encode(array_fill(0, 8, 0.1)),
            'token_count' => str_word_count($content),
        ];
    }
}
