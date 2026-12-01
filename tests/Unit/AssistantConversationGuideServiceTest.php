<?php

namespace Tests\Unit;

use App\Services\AssistantConversationGuideService;
use Tests\TestCase;

class AssistantConversationGuideServiceTest extends TestCase
{
    public function test_root_guide_includes_predefined_placeholders(): void
    {
        $guide = app(AssistantConversationGuideService::class)->forTeam(null, null, 'Acme');

        $this->assertSame('Acme', $guide['title']);
        $this->assertNull($guide['flow_routing_key']);
        $this->assertNotEmpty($guide['placeholders']);
        $this->assertStringStartsWith('Ej.:', $guide['placeholders'][0]);
    }

    public function test_flow_guide_rotates_placeholders_by_routing_key_without_ai(): void
    {
        $service = app(AssistantConversationGuideService::class);

        $citas = $service->placeholdersFor('chat:assistant_citas');
        $tareas = $service->placeholdersFor('chat:assistant_tareas');
        $root = $service->placeholdersFor(null);

        $this->assertNotSame($citas, $tareas);
        $this->assertNotSame($citas, $root);
        $this->assertTrue(collect($citas)->contains(fn (string $line): bool => str_contains(mb_strtolower($line), 'cita')));
        $this->assertTrue(collect($tareas)->contains(fn (string $line): bool => str_contains(mb_strtolower($line), 'tarea')));
    }
}
