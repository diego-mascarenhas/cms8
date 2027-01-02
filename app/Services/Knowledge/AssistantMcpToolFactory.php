<?php

namespace App\Services\Knowledge;

use App\Mcp\Tools\AssistantMcpTool;
use App\Services\AssistantToolsService;

class AssistantMcpToolFactory
{
    public function __construct(
        protected AssistantToolsService $assistantTools,
    ) {}

    /**
     * MCP tools that mirror the assistant catalog. New definitions in
     * AssistantToolsService::getDefinitions() are exposed automatically.
     *
     * @return list<AssistantMcpTool>
     */
    public function tools(): array
    {
        $tools = [];

        foreach ($this->assistantTools->getDefinitions() as $definition)
        {
            $name = trim((string) ($definition['name'] ?? ''));
            if ($name === '')
            {
                continue;
            }

            $schema = $definition['input_schema'] ?? ['type' => 'object', 'properties' => [], 'required' => []];
            $tools[] = new AssistantMcpTool(
                $name,
                (string) ($definition['description'] ?? $name),
                is_array($schema) ? $schema : ['type' => 'object', 'properties' => [], 'required' => []],
            );
        }

        return $tools;
    }
}
