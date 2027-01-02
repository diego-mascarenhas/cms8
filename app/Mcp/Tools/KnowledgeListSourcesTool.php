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
class KnowledgeListSourcesTool extends Tool
{
    use ResolvesKnowledgeActor;

    protected string $name = 'knowledge_list_sources';

    protected string $description = 'List knowledge sources visible to the authenticated team.';

    public function handle(Request $request, KnowledgeRetrieveService $retrieve): Response
    {
        [$user, $teamId] = $this->actor();
        if ($user === null || $teamId === null)
        {
            return Response::error('Unauthenticated or no current team.');
        }

        return Response::text(json_encode([
            'sources' => $retrieve->listSources($teamId, $user),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
