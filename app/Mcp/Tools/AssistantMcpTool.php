<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesKnowledgeActor;
use App\Services\AssistantToolAuthorizationService;
use App\Services\AssistantToolsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class AssistantMcpTool extends Tool
{
    use ResolvesKnowledgeActor;

    /**
     * @param  array{type?: string, properties?: array<string, array<string, mixed>>, required?: list<string>}  $inputSchema
     */
    public function __construct(
        protected string $toolName,
        protected string $toolDescription,
        protected array $inputSchema,
    ) {
        $this->name = $toolName;
        $this->description = $toolDescription;
        $this->title = $toolName;
    }

    public function shouldRegister(): bool
    {
        [$user, $teamId] = $this->actor();
        if ($user === null || $teamId === null)
        {
            return false;
        }

        return app(AssistantToolAuthorizationService::class)
            ->denyReasonForTool($this->toolName, $user, $teamId, false) === null;
    }

    public function handle(Request $request, AssistantToolsService $assistantTools): Response
    {
        [$user, $teamId] = $this->actor();
        if ($user === null || $teamId === null)
        {
            return Response::error('Unauthenticated or no current team.');
        }

        $assistantTools->setRequestContext((int) $user->id, $teamId);

        return Response::text($assistantTools->execute($this->toolName, $request->all()));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $properties = $this->inputSchema['properties'] ?? [];
        $required = $this->inputSchema['required'] ?? [];
        $result = [];

        foreach ($properties as $key => $property)
        {
            if (! is_string($key) || ! is_array($property))
            {
                continue;
            }

            $type = $this->schemaType($schema, $property);
            if (in_array($key, $required, true))
            {
                $type = $type->required();
            }
            $result[$key] = $type;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $property
     */
    private function schemaType(JsonSchema $schema, array $property): Type
    {
        $type = (string) ($property['type'] ?? 'string');
        $builder = match ($type)
        {
            'integer' => $schema->integer(),
            'number' => $schema->number(),
            'boolean' => $schema->boolean(),
            'array' => $this->arrayType($schema, $property),
            'object' => $this->objectType($schema, $property),
            default => $schema->string(),
        };

        $description = trim((string) ($property['description'] ?? ''));
        if ($description !== '')
        {
            $builder = $builder->description($description);
        }

        if (isset($property['enum']) && is_array($property['enum']) && $property['enum'] !== [])
        {
            $builder = $builder->enum(array_values($property['enum']));
        }

        return $builder;
    }

    /**
     * @param  array<string, mixed>  $property
     */
    private function arrayType(JsonSchema $schema, array $property): Type
    {
        $array = $schema->array();
        $items = $property['items'] ?? null;
        if (is_array($items))
        {
            $array = $array->items($this->schemaType($schema, $items));
        }

        return $array;
    }

    /**
     * @param  array<string, mixed>  $property
     */
    private function objectType(JsonSchema $schema, array $property): Type
    {
        $nested = [];
        $required = is_array($property['required'] ?? null) ? $property['required'] : [];
        foreach (($property['properties'] ?? []) as $key => $nestedProperty)
        {
            if (! is_string($key) || ! is_array($nestedProperty))
            {
                continue;
            }

            $type = $this->schemaType($schema, $nestedProperty);
            if (in_array($key, $required, true))
            {
                $type = $type->required();
            }
            $nested[$key] = $type;
        }

        return $schema->object($nested);
    }
}
