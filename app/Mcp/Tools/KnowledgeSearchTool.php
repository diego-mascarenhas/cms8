<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesKnowledgeActor;
use App\Services\Knowledge\KnowledgeRetrieveService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class KnowledgeSearchTool extends Tool
{
    use ResolvesKnowledgeActor;

    protected string $name = 'knowledge_search';

    protected string $description = 'Semantic search over team knowledge. Returns matching chunks with titles and URLs. Use for documentation and unstructured notes, not invoices or CRM records.';

    public function handle(Request $request, KnowledgeRetrieveService $retrieve): Response
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'max:500'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        [$user, $teamId] = $this->actor();
        if ($user === null || $teamId === null)
        {
            return Response::error('Unauthenticated or no current team.');
        }

        if (! $retrieve->ragEnabled())
        {
            return Response::text(json_encode([
                'results' => [],
                'message' => 'Knowledge RAG is disabled.',
            ], JSON_PRETTY_PRINT) ?: '{}');
        }

        $hits = $retrieve->search(
            $teamId,
            (string) $validated['query'],
            $user,
            isset($validated['limit']) ? (int) $validated['limit'] : null,
        );

        return Response::text(json_encode(['results' => $hits], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Natural language search query.')->required(),
            'limit' => $schema->integer()->description('Maximum chunks to return (1-20).'),
        ];
    }
}
