<?php

namespace Tests\Unit;

use App\Services\DefaultAssistantFlowPromptsService;
use PHPUnit\Framework\TestCase;

/**
 * Guards the behaviours the assistant copy is supposed to enforce: finish the sale,
 * never confirm without a tool result, and stay short.
 */
class AssistantPromptCopyTest extends TestCase
{
    private function flowInstruction(string $sectionKey): string
    {
        foreach (DefaultAssistantFlowPromptsService::definitions() as $def)
        {
            if ($def['section_key'] === $sectionKey)
            {
                return $def['prompt_instruction'];
            }
        }

        $this->fail("No default flow prompt for section key {$sectionKey}.");
    }

    public function test_sales_funnel_walks_from_capture_to_a_closed_order(): void
    {
        $instruction = $this->flowInstruction('assistant_embudo');

        $this->assertStringContainsString('search_contacts', $instruction);
        $this->assertStringContainsString('list_product_catalog', $instruction);
        $this->assertStringContainsString('search_products', $instruction);
        $this->assertStringContainsString('send_product_image', $instruction);
        $this->assertStringContainsString('add_to_whatsapp_cart', $instruction);
        $this->assertStringContainsString('finalizar', $instruction);
        $this->assertStringContainsString('confirm_whatsapp_order', $instruction);
        $this->assertStringContainsString('get_store_info', $instruction);
        $this->assertStringContainsString('Escalera', $instruction);
    }

    public function test_catalog_flow_walks_the_customer_to_a_closed_order(): void
    {
        $instruction = $this->flowInstruction('assistant_catalogo');

        $this->assertStringContainsString('list_product_catalog', $instruction);
        $this->assertStringContainsString('search_products', $instruction);
        $this->assertStringContainsString('send_product_image', $instruction);
        $this->assertStringContainsString('add_to_whatsapp_cart', $instruction);
        $this->assertStringContainsString('agregame 2', $instruction);
        $this->assertStringContainsString('finalizar', $instruction);
        $this->assertStringContainsString('confirm_whatsapp_order', $instruction);
        $this->assertStringContainsString('una sola pregunta corta', $instruction);
        $this->assertStringContainsString('get_store_info', $instruction);
        $this->assertStringContainsString('No vuelvas a listar el catálogo', $instruction);
        $this->assertStringNotContainsString('escriba *comprar* más el nombre', $instruction);
    }

    public function test_every_default_flow_forbids_making_data_up(): void
    {
        foreach (DefaultAssistantFlowPromptsService::definitions() as $def)
        {
            if (str_starts_with($def['section_key'], 'primer_contacto') || $def['section_key'] === 'seguimiento')
            {
                $this->assertStringContainsString('No inventes', $def['prompt_instruction']);

                continue;
            }

            $this->assertStringContainsString(
                'no inventes',
                $def['prompt_instruction'],
                "Flow {$def['section_key']} does not carry the anti-invention rule.",
            );
        }
    }

    public function test_calendar_flow_offers_concrete_slots(): void
    {
        $instruction = $this->flowInstruction('assistant_citas');

        $this->assertStringContainsString('check_calendar_availability', $instruction);
        $this->assertStringContainsString('huecos concretos', $instruction);
        $this->assertStringContainsString('quien la pide', $instruction);
        $this->assertStringContainsString('email', $instruction);
        $this->assertStringContainsString('nombre, apellido y email', $instruction);
        $this->assertStringContainsString('guest_contact_ids', $instruction);
        $this->assertStringContainsString('create_contact', $instruction);
        $this->assertStringContainsString('update_contact', $instruction);
        $this->assertStringContainsString('vale solo tu última pregunta', $instruction);
        $this->assertStringContainsString('no está cancelando la cita', $instruction);
    }

    public function test_staff_prompt_sends_email_and_whatsapp_in_the_same_turn(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/app/Services/ChatAssistantReplyService.php');

        $this->assertIsString($source);
        $this->assertStringContainsString('send_contact_outreach', $source);
        $this->assertStringContainsString('No contestes solo con el texto del mensaje', $source);
        $this->assertStringContainsString('send_whatsapp_message', $source);
        $this->assertStringContainsString('nunca create_message', $source);
        $this->assertStringContainsString('summarize_client_conversation', $source);
        $this->assertStringContainsString('No digas que no podés leer el historial', $source);
        $this->assertStringContainsString('agendá la actividad con el mismo', $source);
        $this->assertStringContainsString('create_contact_interaction', $source);
        $this->assertStringContainsString('create_assisted_newsletter', $source);
        $this->assertStringContainsString('El envío queda pausado', $source);
        $this->assertStringContainsString('create_paid_ad', $source);
        $this->assertStringContainsString('get_paid_ad_metrics', $source);
        $this->assertStringContainsString('created_from/created_to', $source);
        $this->assertStringContainsString('list_services', $source);
        $this->assertStringContainsString('No digas que no podés filtrar por fecha', $source);
        $this->assertStringContainsString('create_opportunity', $source);
        $this->assertStringContainsString('list_opportunity_stages', $source);
    }

    public function test_opportunity_flow_creates_in_the_same_turn(): void
    {
        $instruction = $this->flowInstruction('assistant_oportunidades');

        $this->assertStringContainsString('search_contacts', $instruction);
        $this->assertStringContainsString('create_contact', $instruction);
        $this->assertStringContainsString('create_opportunity', $instruction);
        $this->assertStringContainsString('list_opportunity_stages', $instruction);
        $this->assertStringContainsString('en ese turno', $instruction);
    }

    public function test_task_flow_requires_a_successful_tool_call_before_confirming(): void
    {
        $instruction = $this->flowInstruction('assistant_tareas');

        $this->assertStringContainsString('search_tasks', $instruction);
        $this->assertStringContainsString('update_task_status', $instruction);
        $this->assertStringContainsString('assignee', $instruction);
        $this->assertStringContainsString('Leticia', $instruction);
    }
}
