<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatAssistantEmptySuggestionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_view_shows_the_same_root_suggestions_as_the_agent_sidebar(): void
    {
        [$user] = $this->assistantUser();

        $response = $this->actingAs($user)->get(route('chat.index', ['view' => 'assistant']));

        $response->assertOk();
        $response->assertSee('id="assistant-suggestions-source"', false);
        $response->assertSee('Hola. Soy el asistente del equipo. Pedime lo que necesitás con tus palabras: leads, finanzas, un mensaje, una factura, un pedido, publicidad…', false);
        $response->assertSee('La operativa del día, en una frase.', false);
        $response->assertDontSee('¡Bienvenido!', false);
        $response->assertSee('>Cargar una factura<', false);
        $response->assertSee('>Mostrar productos<', false);
        $response->assertSee('>Informe de finanzas<', false);
        $response->assertSee('>Leads y seguimiento<', false);
        $response->assertSee('>Escribirle a un cliente<', false);
        $response->assertSee('>Resumir una charla<', false);
        $response->assertSee('>Agendar cita o actividad<', false);
        $response->assertSee('data-prompt="Quiero cargar una factura de un proveedor"', false);
        $response->assertDontSee('>Crear contacto<', false);
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function assistantUser(): array
    {
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);

        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();

        return [$user->refresh(), $team];
    }
}
