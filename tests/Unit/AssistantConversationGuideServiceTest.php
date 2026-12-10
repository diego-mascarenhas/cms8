<?php

namespace Tests\Unit;

use App\Services\AssistantConversationGuideService;
use Tests\TestCase;

class AssistantConversationGuideServiceTest extends TestCase
{
    public function test_root_guide_includes_predefined_placeholders(): void
    {
        $guide = app(AssistantConversationGuideService::class)->forTeam(null, null, 'Acme');

        $this->assertSame(
            'Hola. Soy el asistente del equipo. Pedime lo que necesitás con tus palabras: leads, finanzas, un mensaje, una factura, un pedido, publicidad…',
            app(AssistantConversationGuideService::class)->welcomeMessage(),
        );
        $this->assertSame('Acme', $guide['title']);
        $this->assertSame('La operativa del día, en una frase.', $guide['copy']);
        $this->assertNull($guide['flow_routing_key']);
        $labels = array_column($guide['items'], 'label');
        $this->assertSame('Cargar una factura', $labels[0]);
        $this->assertContains('Mostrar productos', $labels);
        $this->assertContains('Informe de finanzas', $labels);
        $this->assertContains('Leads y seguimiento', $labels);
        $this->assertContains('Hacer un presupuesto', $labels);
        $this->assertNotEmpty($guide['placeholders']);
        $this->assertStringContainsString('factura', mb_strtolower($guide['placeholders'][0]));
    }

    public function test_next_action_example_follows_the_lead_instead_of_an_invoice(): void
    {
        $service = app(AssistantConversationGuideService::class);
        $reply = <<<'TXT'
¿Qué necesitás hacer con ese lead?
Podés:
- *Crear un contacto nuevo* en el CRM
- *Calificar y vender* por WhatsApp
TXT;
        $example = $service->exampleFromAssistantReply($reply);

        $this->assertSame('Ej.: crear un contacto nuevo en el CRM', $example);

        $guide = $service->forTeam(null, null, 'Acme', $example);

        $this->assertSame('Ej.: crear un contacto nuevo en el CRM', $guide['placeholders'][0]);
        $this->assertStringNotContainsString('factura', mb_strtolower($guide['placeholders'][0]));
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

    public function test_admin_and_marketing_placeholders_cover_operations(): void
    {
        $service = app(AssistantConversationGuideService::class);

        $admin = collect($service->placeholdersFor('chat:assistant_administracion'))
            ->map(fn (string $line): string => mb_strtolower($line))
            ->implode(' ');
        $marketing = collect($service->placeholdersFor('chat:assistant_campanas'))
            ->map(fn (string $line): string => mb_strtolower($line))
            ->implode(' ');
        $hosting = collect($service->placeholdersFor('chat:assistant_hosting'))
            ->map(fn (string $line): string => mb_strtolower($line))
            ->implode(' ');
        $tickets = collect($service->placeholdersFor('chat:assistant_tickets'))
            ->map(fn (string $line): string => mb_strtolower($line))
            ->implode(' ');

        $this->assertStringContainsString('factura', $admin);
        $this->assertStringContainsString('ticket', $admin);
        $this->assertStringContainsString('email', $admin);
        $this->assertStringContainsString('acceso', $admin);
        $this->assertStringContainsString('cotización', $admin);
        $this->assertStringContainsString('campaña', $marketing);
        $this->assertStringContainsString('plantilla', $marketing);
        $this->assertStringContainsString('hosting', $hosting);
        $this->assertStringContainsString('plan', $hosting);
        $this->assertStringContainsString('ticket', $tickets);
    }
}
