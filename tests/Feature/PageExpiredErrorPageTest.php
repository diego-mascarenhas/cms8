<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PageExpiredErrorPageTest extends TestCase
{
    public function test_page_expired_response_renders_the_branded_error_screen(): void
    {
        Route::middleware('web')->post('/__test/page-expired', function ()
        {
            abort(419);
        });

        $this->from('/login')
            ->post('/__test/page-expired')
            ->assertStatus(419)
            ->assertSee('Página expirada', false)
            ->assertSee('Tu sesión ha caducado. Recarga la página e inténtalo de nuevo.', false)
            ->assertSee('Recargar la página', false)
            ->assertSee('page-misc-error.png', false)
            ->assertSee('misc-wrapper', false)
            ->assertDontSee('PÁGINA EXPIRADA', false)
            ->assertDontSee('bg-gray-100 dark:bg-gray-900', false);
    }

    public function test_csrf_mismatch_renders_the_branded_error_screen(): void
    {
        $this->app['env'] = 'local';

        $this->from('/login')
            ->post('/login', [
                'email' => 'user@example.test',
                'password' => 'password',
            ])
            ->assertStatus(419)
            ->assertSee('Página expirada', false)
            ->assertSee('page-misc-error.png', false)
            ->assertSee(url('/login'), false)
            ->assertDontSee('PÁGINA EXPIRADA', false)
            ->assertDontSee('bg-gray-100 dark:bg-gray-900', false);
    }

    public function test_json_page_expired_response_stays_json(): void
    {
        $this->app['env'] = 'local';

        $this->postJson('/login', [
            'email' => 'user@example.test',
            'password' => 'password',
        ])
            ->assertStatus(419)
            ->assertJsonStructure(['message']);
    }
}
