<?php

namespace App\Services\Knowledge;

use Laravel\Ai\Embeddings;
use RuntimeException;

class KnowledgeEmbeddingService
{
    /**
     * @param  list<string>  $inputs
     * @return list<list<float>>
     */
    public function embed(array $inputs): array
    {
        if (! config('knowledge.rag_enabled'))
        {
            return [];
        }

        $inputs = array_values(array_filter($inputs, fn (string $text): bool => trim($text) !== ''));
        if ($inputs === [])
        {
            return [];
        }

        $provider = (string) (config('ai.tasks.embedding.provider') ?: config('ai.default_for_embeddings', 'openai'));
        $model = config('ai.tasks.embedding.model');
        $model = is_string($model) && trim($model) !== '' ? trim($model) : null;
        $dimensions = (int) config('knowledge.embedding_dimensions', 1536);

        $pending = Embeddings::for($inputs)->dimensions($dimensions);
        if (config('ai.caching.embeddings.cache'))
        {
            $pending->cache();
        }

        $response = $pending->generate($provider, $model);
        $vectors = [];
        foreach ($response->embeddings as $vector)
        {
            if (! is_array($vector) || $vector === [])
            {
                throw new RuntimeException('Embedding provider returned an empty vector.');
            }
            $vectors[] = array_map('floatval', $vector);
        }

        return $vectors;
    }

    /**
     * @return list<float>
     */
    public function embedQuery(string $query): array
    {
        $vectors = $this->embed([$query]);

        return $vectors[0] ?? [];
    }
}
