<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\KnowledgeListSourcesTool;
use App\Mcp\Tools\KnowledgeSearchTool;
use Laravel\Mcp\Server;

class KnowledgeServer extends Server
{
    protected string $name = 'CMS8 Knowledge';

    protected string $version = '1.0.0';

    protected string $instructions = <<<'MARKDOWN'
        Search this team's unstructured knowledge (help, published CMS pages, project notes).
        Use knowledge_search for semantic lookup and knowledge_list_sources to see what is indexed.
        Do not use this server for invoices, balances, or CRM records.
    MARKDOWN;

    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = [
        KnowledgeSearchTool::class,
        KnowledgeListSourcesTool::class,
    ];
}
