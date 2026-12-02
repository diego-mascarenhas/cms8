<?php

namespace Tests\Unit;

use App\Support\AssistantCustomerText;
use PHPUnit\Framework\TestCase;

class AssistantCustomerTextTest extends TestCase
{
    public function test_extract_embedded_images_removes_markdown_and_keeps_caption_text(): void
    {
        $raw = 'Claro, acá está la foto del Filtro de aire (FIL-021): ![Filtro de aire](https://revisionalpha.com/storage/products/filtro-aire.jpg) ¿Algo más?';
        $extracted = AssistantCustomerText::extractEmbeddedImages($raw);

        $this->assertSame(
            'Claro, acá está la foto del Filtro de aire (FIL-021): ¿Algo más?',
            $extracted['text'],
        );
        $this->assertCount(1, $extracted['attachments']);
        $this->assertSame('Filtro de aire', $extracted['attachments'][0]['name']);
        $this->assertSame(
            'https://revisionalpha.com/storage/products/filtro-aire.jpg',
            $extracted['attachments'][0]['url'],
        );
    }

    public function test_strips_echoed_flow_committed_marker(): void
    {
        $raw = 'FLOW_COMMITTED:{"routing_key":"chat:assistantpresupuesto","label":"Pedido de presupuesto"}';

        $this->assertSame('', AssistantCustomerText::stripMachineMarkers($raw));
        $this->assertSame('chat:assistantpresupuesto', AssistantCustomerText::parseCommittedPayload($raw)['routing_key'] ?? null);
        $this->assertStringContainsString(
            'te armo el pedido',
            AssistantCustomerText::afterCommitFallback(AssistantCustomerText::parseCommittedPayload($raw)),
        );
    }

    public function test_keeps_natural_text_around_the_marker(): void
    {
        $raw = "Dale, lo vemos.\nFLOW_COMMITTED:{\"routing_key\":\"chat:assistant_presupuesto\",\"label\":\"Pedido de presupuesto\"}\n¿Para cuándo?";

        $this->assertSame("Dale, lo vemos.\n¿Para cuándo?", AssistantCustomerText::stripMachineMarkers($raw));
    }

    public function test_strips_leaked_calendar_tool_json_and_asks_for_a_time(): void
    {
        $raw = "Voy a consultar la disponibilidad de mañana en la agenda. Dame un momento.\n\n```json\n{\"tool\": \"check_calendar_availability\", \"date\": \"2025-07-16\"}\n```";

        $this->assertSame('check_calendar_availability', AssistantCustomerText::leakedToolName($raw));
        $this->assertTrue(AssistantCustomerText::looksLikeToolStall(AssistantCustomerText::stripMachineMarkers($raw)));
        $this->assertStringNotContainsString('check_calendar_availability', AssistantCustomerText::stripMachineMarkers($raw));
        $this->assertStringContainsString(
            'horario',
            AssistantCustomerText::afterLeakedToolFallback(AssistantCustomerText::leakedToolName($raw)),
        );
    }

    public function test_keeps_natural_text_when_leaked_json_is_not_a_stall(): void
    {
        $raw = "Tenemos hueco a las 10.\n{\"tool\": \"check_calendar_availability\", \"start\": \"2026-09-01 10:00:00\"}";

        $this->assertSame('Tenemos hueco a las 10.', AssistantCustomerText::stripMachineMarkers($raw));
        $this->assertFalse(AssistantCustomerText::looksLikeToolStall(AssistantCustomerText::stripMachineMarkers($raw)));
    }

    public function test_strips_leaked_search_contacts_fence_and_converts_paso_bold(): void
    {
        $raw = "Voy a buscar el contacto en el CRM.\n\n**Paso 1:** Busco el contacto \"Tester App\".\n\n```json\nsearch_contacts(\"Tester App\")\n```";

        $this->assertSame('search_contacts', AssistantCustomerText::leakedToolName($raw));
        $stripped = AssistantCustomerText::stripMachineMarkers($raw);
        $this->assertStringNotContainsString('search_contacts', $stripped);
        $this->assertStringNotContainsString('```', $stripped);
        $this->assertStringNotContainsString('**', $stripped);
        $this->assertTrue(AssistantCustomerText::looksLikeToolStall($stripped));
    }

    public function test_strips_function_calls_xml_and_detects_tool_name(): void
    {
        $raw = 'Hola, te muestro lo que tenemos disponible. Déjame traerte el catálogo: <function_calls> [{"tool_name": "list_product_catalog", "parameters": {}}] </function_calls> <function_calls> [{"tool_name": "';

        $this->assertSame('list_product_catalog', AssistantCustomerText::leakedToolName($raw));
        $stripped = AssistantCustomerText::stripMachineMarkers($raw);
        $this->assertStringNotContainsString('function_calls', $stripped);
        $this->assertStringNotContainsString('list_product_catalog', $stripped);
        $this->assertTrue(AssistantCustomerText::looksLikeToolStall($stripped));
    }
}
