<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\KnowledgeListSourcesTool;
use App\Mcp\Tools\KnowledgeSearchTool;
use App\Services\Knowledge\AssistantMcpToolFactory;
use Laravel\Mcp\Server;

class KnowledgeServer extends Server
{
    protected string $name = 'CMS8';

    protected string $version = '1.1.0';

    protected string $instructions = <<<'MARKDOWN'
        CMS8 team tools. The catalog matches the in-app assistant: contacts, calendar, messages, tasks, invoices, hosting, and more.
        Use knowledge_search and knowledge_list_sources for unstructured documentation.
        Use the assistant tools for CRM records and actions such as sending outreach or creating a calendar event.
        New assistant tools appear here automatically after they are added to AssistantToolsService.
        Authorization follows the authenticated team user.
    MARKDOWN;

    public int $maxPaginationLength = 250;

    public int $defaultPaginationLength = 250;

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>|\Laravel\Mcp\Server\Tool>
     */
    protected array $tools = [];

    protected function boot(): void
    {
        $this->tools = [
            KnowledgeSearchTool::class,
            KnowledgeListSourcesTool::class,
            ...app(AssistantMcpToolFactory::class)->tools(),
        ];
    }
}
