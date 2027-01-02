<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class KnowledgeRetrieveService
{
    public function __construct(
        protected KnowledgeEmbeddingService $embeddings,
    ) {}

    public function ragEnabled(): bool
    {
        return (bool) config('knowledge.rag_enabled');
    }

    /**
     * @return list<array{chunk_id: int, content: string, score: float, title: string, url: ?string, source_type: string, source_key: string, permission: string}>
     */
    public function search(int $teamId, string $query, ?User $user = null, ?int $limit = null): array
    {
        if (! $this->ragEnabled())
        {
            return [];
        }

        $query = trim($query);
        if ($query === '')
        {
            return [];
        }

        $limit = max(1, min($limit ?? (int) config('knowledge.search_limit', 8), 20));
        $vector = $this->embeddings->embedQuery($query);
        if ($vector === [])
        {
            return [];
        }

        $staff = $this->userIsStaff($user, $teamId);
        $driver = DB::connection()->getDriverName();

        $rows = $driver === 'pgsql'
            ? $this->searchPostgres($teamId, $vector, $limit, $staff)
            : $this->searchInPhp($teamId, $vector, $limit, $staff);

        return $rows;
    }

    /**
     * @return list<array{id: int, team_id: ?int, source_type: string, source_key: string, title: string, url: ?string, permission: string, indexed_at: ?string}>
     */
    public function listSources(int $teamId, ?User $user = null): array
    {
        $staff = $this->userIsStaff($user, $teamId);

        return KnowledgeSource::query()
            ->visibleToTeam($teamId)
            ->when(! $staff, fn ($query) => $query->where('permission', 'team'))
            ->orderBy('source_type')
            ->orderBy('title')
            ->get()
            ->map(fn (KnowledgeSource $source): array => [
                'id' => (int) $source->id,
                'team_id' => $source->team_id !== null ? (int) $source->team_id : null,
                'source_type' => $source->source_type->value,
                'source_key' => (string) $source->source_key,
                'title' => (string) $source->title,
                'url' => $source->url,
                'permission' => (string) $source->permission,
                'indexed_at' => $source->indexed_at?->toIso8601String(),
            ])
            ->all();
    }

    public function formatSearchResults(array $hits): string
    {
        if ($hits === [])
        {
            return 'No knowledge matches for that query.';
        }

        $lines = [];
        foreach ($hits as $index => $hit)
        {
            $citation = trim(($hit['title'] ?? '').' '.($hit['url'] ?? ''));
            $lines[] = ($index + 1).'. '.$citation."\n".$hit['content'];
        }

        return implode("\n\n", $lines);
    }

    /**
     * @param  list<float>  $vector
     * @return list<array{chunk_id: int, content: string, score: float, title: string, url: ?string, source_type: string, source_key: string, permission: string}>
     */
    private function searchPostgres(int $teamId, array $vector, int $limit, bool $staff): array
    {
        $literal = '['.implode(',', array_map(static fn (float $value): string => sprintf('%.8F', $value), $vector)).']';

        $sql = '
            SELECT
                knowledge_chunks.id AS chunk_id,
                knowledge_chunks.content,
                (1 - (knowledge_chunks.embedding <=> ?::vector)) AS score,
                knowledge_sources.title,
                knowledge_sources.url,
                knowledge_sources.source_type,
                knowledge_sources.source_key,
                knowledge_sources.permission
            FROM knowledge_chunks
            INNER JOIN knowledge_sources ON knowledge_sources.id = knowledge_chunks.knowledge_source_id
            WHERE (knowledge_chunks.team_id = ? OR knowledge_chunks.team_id IS NULL)
              AND knowledge_chunks.embedding IS NOT NULL
        ';
        $bindings = [$literal, $teamId];
        if (! $staff)
        {
            $sql .= ' AND knowledge_sources.permission = ?';
            $bindings[] = 'team';
        }
        $sql .= ' ORDER BY knowledge_chunks.embedding <=> ?::vector LIMIT '.$limit;
        $bindings[] = $literal;

        $results = [];
        foreach (DB::select($sql, $bindings) as $row)
        {
            $results[] = [
                'chunk_id' => (int) $row->chunk_id,
                'content' => (string) $row->content,
                'score' => (float) $row->score,
                'title' => (string) $row->title,
                'url' => $row->url !== null ? (string) $row->url : null,
                'source_type' => (string) $row->source_type,
                'source_key' => (string) $row->source_key,
                'permission' => (string) $row->permission,
            ];
        }

        return $results;
    }

    /**
     * @param  list<float>  $vector
     * @return list<array{chunk_id: int, content: string, score: float, title: string, url: ?string, source_type: string, source_key: string, permission: string}>
     */
    private function searchInPhp(int $teamId, array $vector, int $limit, bool $staff): array
    {
        $chunks = KnowledgeChunk::query()
            ->with('source')
            ->where(function ($query) use ($teamId): void
            {
                $query->where('team_id', $teamId)->orWhereNull('team_id');
            })
            ->whereNotNull('embedding')
            ->get();

        /** @var Collection<int, array{chunk_id: int, content: string, score: float, title: string, url: ?string, source_type: string, source_key: string, permission: string}> $scored */
        $scored = $chunks
            ->filter(function (KnowledgeChunk $chunk) use ($staff): bool
            {
                $source = $chunk->source;
                if ($source === null)
                {
                    return false;
                }

                return $staff || $source->permission === 'team';
            })
            ->map(function (KnowledgeChunk $chunk) use ($vector): array
            {
                $source = $chunk->source;

                return [
                    'chunk_id' => (int) $chunk->id,
                    'content' => (string) $chunk->content,
                    'score' => $this->cosineSimilarity($vector, $chunk->embeddingVector()),
                    'title' => (string) ($source?->title ?? ''),
                    'url' => $source?->url,
                    'source_type' => $source?->source_type->value ?? '',
                    'source_key' => (string) ($source?->source_key ?? ''),
                    'permission' => (string) ($source?->permission ?? 'team'),
                ];
            })
            ->sortByDesc('score')
            ->take($limit)
            ->values();

        return $scored->all();
    }

    /**
     * @param  list<float>  $left
     * @param  list<float>  $right
     */
    private function cosineSimilarity(array $left, array $right): float
    {
        $length = min(count($left), count($right));
        if ($length === 0)
        {
            return 0.0;
        }

        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;
        for ($i = 0; $i < $length; $i++)
        {
            $dot += $left[$i] * $right[$i];
            $leftNorm += $left[$i] * $left[$i];
            $rightNorm += $right[$i] * $right[$i];
        }

        if ($leftNorm <= 0.0 || $rightNorm <= 0.0)
        {
            return 0.0;
        }

        return $dot / (sqrt($leftNorm) * sqrt($rightNorm));
    }

    private function userIsStaff(?User $user, int $teamId): bool
    {
        if ($user === null)
        {
            return false;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if ($team === null)
        {
            return false;
        }

        if ($user->actsAsClientOnTeam($team))
        {
            return false;
        }

        return $user->hasRoleOnTeam($team, ['root', 'admin', 'editor', 'collaborator'])
            || $user->ownsTeam($team)
            || $user->spatieHasRole('root');
    }
}
