<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Module;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantToolsService;
use App\Services\Mail\MailerNewsGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantNewsletterToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_assisted_newsletter_saves_the_generated_mail_paused(): void
    {
        $user = $this->createAdminWithMailer();

        $this->mock(MailerNewsGenerationService::class, function ($mock): void
        {
            $mock->shouldReceive('generate')
                ->once()
                ->andReturn([
                    'name' => 'Novedades de marzo',
                    'text' => 'Lo que cambió este mes y cómo probarlo.',
                    'html' => '<p>Hola {{nombre}}</p>',
                    'css' => '',
                ]);
        });

        $out = $this->assistantTools($user)->execute('create_assisted_newsletter', [
            'goal_type' => 'Newsletter',
            'goal' => 'Que lean las novedades del mes y abran el producto.',
            'cta' => 'Probar ahora',
            'audience' => 'Clientes que ya usan el producto y quieren novedades.',
            'offer' => 'Resumen mensual con tres cambios que ya pueden usar.',
            'tone' => 'Cercano',
        ]);

        $this->assertStringContainsString('Newsletter creado: Novedades de marzo', $out);
        $this->assertStringContainsString('El envío quedó pausado', $out);
        $this->assertStringNotContainsString('<p>Hola', $out);

        $message = Message::withoutGlobalScopes()->where('team_id', $user->currentTeam->id)->first();
        $this->assertNotNull($message);
        $this->assertSame('Novedades de marzo', $message->name);
        $this->assertSame('Lo que cambió este mes y cómo probarlo.', $message->text);
        $this->assertSame('<p>Hola {{nombre}}</p>', $message->mail_html);
        $this->assertSame(1, (int) $message->type_id);
        $this->assertSame(0, (int) $message->status_id);
        $this->assertNull($message->template_id);
    }

    public function test_assisted_newsletter_asks_for_the_missing_offer(): void
    {
        $user = $this->createAdminWithMailer();

        $this->mock(MailerNewsGenerationService::class, function ($mock): void
        {
            $mock->shouldReceive('generate')->never();
        });

        $out = $this->assistantTools($user)->execute('create_assisted_newsletter', [
            'goal_type' => 'newsletter',
            'goal' => 'Que lean las novedades del mes y abran el producto.',
            'cta' => 'Probar ahora',
            'audience' => 'Clientes que ya usan el producto y quieren novedades.',
            'offer' => 'corto',
            'tone' => 'cercano',
        ]);

        $this->assertSame('Contá la novedad o la oferta (al menos 10 caracteres).', $out);
        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    private function assistantTools(User $user): AssistantToolsService
    {
        $this->actingAs($user);
        $service = app(AssistantToolsService::class);
        $service->clearRequestContext();
        $service->setRequestContext($user->id, (int) $user->currentTeam->id, null);

        return $service;
    }

    private function createAdminWithMailer(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->current_team_id = $team->id;
        $user->save();
        $user->assignRole($role);

        Module::query()->firstOrCreate(
            ['key' => 'mailer'],
            [
                'name' => 'Mailer',
                'icon' => 'mail',
                'description' => 'Mailer',
                'is_core' => false,
                'status' => 1,
            ],
        );
        $user->currentTeam->enableModule('mailer');

        return $user->refresh();
    }
}
