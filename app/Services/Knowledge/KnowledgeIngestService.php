<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeSource;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class KnowledgeIngestService
{
    public function __construct(
        protected KnowledgeSourceCatalog $catalog,
        protected KnowledgeChunker $chunker,
        protected KnowledgeEmbeddingService $embeddings,
    ) {}

    public function ragEnabled(): bool
    {
        return (bool) config('knowledge.rag_enabled');
    }

    public function indexHelp(): int
    {
        if (! $this->ragEnabled())
        {
            return 0;
        }

        return $this->indexDocuments(null, $this->catalog->helpDocuments());
    }

    public function indexTeam(int $teamId): int
    {
        if (! $this->ragEnabled())
        {
            return 0;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if ($team === null)
        {
            return 0;
        }

        return $this->indexDocuments($teamId, $this->catalog->teamDocuments($teamId));
    }

    /**
     * @param  list<array{source_type: string, source_key: string, title: string, url: ?string, locale: string, permission: string, body: string}>  $documents
     */
    public function indexDocuments(?int $teamId, array $documents): int
    {
        if (! $this->ragEnabled())
        {
            return 0;
        }

        $indexed = 0;
        $seenKeys = [];

        foreach ($documents as $document)
        {
            $seenKeys[] = $document['source_type'].':'.$document['source_key'];
            if ($this->upsertDocument($teamId, $document))
            {
                $indexed++;
            }
        }

        $this->pruneMissing($teamId, $documents);

        return $indexed;
    }

    /**
     * @param  array{source_type: string, source_key: string, title: string, url: ?string, locale: string, permission: string, body: string}  $payload
     */
    private function upsertDocument(?int $teamId, array $payload): bool
    {
        $hash = hash('sha256', $payload['title']."\n".$payload['body']);

        $sourceQuery = KnowledgeSource::query()
            ->where('source_type', $payload['source_type'])
            ->where('source_key', $payload['source_key']);
        if ($teamId === null)
        {
            $sourceQuery->whereNull('team_id');
        } else
        {
            $sourceQuery->where('team_id', $teamId);
        }

        $source = $sourceQuery->first();
        if ($source !== null && $source->content_hash === $hash && $source->chunks()->whereNotNull('embedding')->exists())
        {
            $source->forceFill([
                'title' => $payload['title'],
                'url' => $payload['url'],
                'locale' => $payload['locale'],
                'permission' => $payload['permission'],
                'indexed_at' => now(),
            ])->save();

            return false;
        }

        $attributes = [
            'title' => $payload['title'],
            'url' => $payload['url'],
            'locale' => $payload['locale'],
            'permission' => $payload['permission'],
            'content_hash' => $hash,
            'indexed_at' => now(),
        ];

        if ($source === null)
        {
            $source = KnowledgeSource::query()->create($attributes + [
                'team_id' => $teamId,
                'source_type' => $payload['source_type'],
                'source_key' => $payload['source_key'],
            ]);
        } else
        {
            $source->forceFill($attributes)->save();
        }

        $document = KnowledgeDocument::query()->updateOrCreate(
            [
                'knowledge_source_id' => $source->id,
            ],
            [
                'team_id' => $teamId,
                'title' => $payload['title'],
                'body' => $payload['body'],
                'content_hash' => $hash,
                'metadata' => [
                    'source_type' => $payload['source_type'],
                    'url' => $payload['url'],
                    'locale' => $payload['locale'],
                    'permission' => $payload['permission'],
                ],
            ],
        );

        KnowledgeChunk::query()->where('knowledge_document_id', $document->id)->delete();

        $chunks = $this->chunker->chunk($payload['body']);
        if ($chunks === [])
        {
            return true;
        }

        try
        {
            $vectors = $this->embeddings->embed($chunks);
        } catch (Throwable $exception)
        {
            Log::error('Knowledge embedding failed', [
                'source_id' => $source->id,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        foreach ($chunks as $position => $content)
        {
            $chunk = KnowledgeChunk::query()->create([
                'team_id' => $teamId,
                'knowledge_source_id' => $source->id,
                'knowledge_document_id' => $document->id,
                'position' => $position,
                'content' => $content,
                'token_count' => str_word_count($content),
            ]);

            $vector = $vectors[$position] ?? [];
            $this->storeEmbedding($chunk, $vector);
        }

        return true;
    }

    /**
     * @param  list<float>  $vector
     */
    private function storeEmbedding(KnowledgeChunk $chunk, array $vector): void
    {
        if ($vector === [])
        {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql')
        {
            $literal = '['.implode(',', array_map(static fn (float $value): string => sprintf('%.8F', $value), $vector)).']';
            DB::update('UPDATE knowledge_chunks SET embedding = ?::vector WHERE id = ?', [$literal, $chunk->id]);

            return;
        }

        $chunk->forceFill(['embedding' => json_encode($vector)])->save();
    }

    /**
     * @param  list<array{source_type: string, source_key: string}>  $documents
     */
    private function pruneMissing(?int $teamId, array $documents): void
    {
        $keep = [];
        foreach ($documents as $document)
        {
            $keep[$document['source_type'].'|'.$document['source_key']] = true;
        }

        $query = KnowledgeSource::query();
        if ($teamId === null)
        {
            $query->whereNull('team_id');
        } else
        {
            $query->where('team_id', $teamId);
        }

        foreach ($query->get() as $source)
        {
            $key = $source->source_type->value.'|'.$source->source_key;
            if (! isset($keep[$key]))
            {
                $source->delete();
            }
        }
    }
}
