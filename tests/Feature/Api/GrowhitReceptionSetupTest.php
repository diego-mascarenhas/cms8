<?php

namespace Tests\Feature\Api;

use App\Models\Mailbox;
use App\Models\User;
use App\Support\WhatsAppDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitReceptionSetupTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    private function scope(User $user): string
    {
        return '?gameTeam='.$user->current_team_id.'&gameUser='.$user->id;
    }

    public function test_guests_and_staff_cannot_configure_reception(): void
    {
        $this->getJson('/api/growhit-game/line')->assertUnauthorized();
        $this->postJson('/api/growhit-game/mailbox')->assertUnauthorized();
        $owner = $this->manager();
        $member = User::factory()->create(['current_team_id' => $owner->current_team_id]);
        $member->assignRole('admin');
        $owner->currentTeam->users()->attach($member->id, ['role' => 'employee']);
        $this->withToken($member->createToken('game-test')->plainTextToken);

        $this->getJson('/api/growhit-game/line'.$this->scope($member))->assertForbidden();
        $this->postJson('/api/growhit-game/mailbox'.$this->scope($member), ['confirmed' => true])->assertForbidden();
    }

    public function test_whatsapp_setup_returns_a_scannable_qr_without_leaking_the_link_token(): void
    {
        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://wa.test');
        $png = str_repeat(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true), 40);
        Http::fake([
            'wa.test/status*' => Http::response(['status' => 'waiting_qr', 'number' => null]),
            'wa.test/qr.png*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'wa.test/warmup*' => Http::response(['ok' => true]),
            'wa.test/refresh*' => Http::response(['ok' => true]),
        ]);
        $owner = $this->manager();
        $scope = $this->scope($owner);

        $this->getJson('/api/growhit-game/line'.$scope)->assertOk()
            ->assertJsonPath('driver', 'local')->assertJsonPath('connected', false)
            ->assertJsonPath('status', 'waiting_qr')->assertJsonPath('qr', base64_encode($png))
            ->assertJsonMissingPath('link_token');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/qr.png')
            && str_contains($request->url(), 'team_id='.$owner->current_team_id)
            && str_contains($request->url(), 'link_token='));

        $this->postJson('/api/growhit-game/line'.$scope, ['confirmed' => true, 'action' => 'warmup'])->assertOk()
            ->assertJsonPath('qr', base64_encode($png));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/warmup'));
        $this->postJson('/api/growhit-game/line'.$scope, ['confirmed' => true, 'action' => 'refresh'])->assertOk();
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/refresh'));
        $this->postJson('/api/growhit-game/line'.$scope, ['action' => 'warmup'])->assertUnprocessable();
        $this->getJson('/api/growhit-game/line?gameTeam=9999&gameUser='.$owner->id)->assertConflict();
    }

    public function test_missing_qr_and_non_local_lines_do_not_return_an_image(): void
    {
        Config::set('whatsapp.driver', 'local');
        Config::set('whatsapp.local.base_url', 'http://wa.test');
        Http::fake([
            'wa.test/status*' => Http::response(['status' => 'waiting_qr']),
            'wa.test/qr.png*' => Http::response('', 404),
        ]);
        $owner = $this->manager();
        $scope = $this->scope($owner);

        $this->getJson('/api/growhit-game/line'.$scope)->assertOk()->assertJsonPath('qr', null);

        $owner->currentTeam->setSetting(WhatsAppDriver::SETTING_KEY, WhatsAppDriver::TWILIO);
        $this->postJson('/api/growhit-game/line'.$scope, ['confirmed' => true, 'action' => 'warmup'])
            ->assertUnprocessable()->assertJsonPath('message', 'Esta línea no se vincula con un código QR.');
    }

    public function test_mailbox_setup_creates_the_company_mailbox(): void
    {
        $owner = $this->manager();
        $url = '/api/growhit-game/mailbox'.$this->scope($owner);
        $this->postJson($url, [
            'confirmed' => true, 'host' => 'imap.example.com', 'username' => 'hola@example.com', 'password' => 'secret-pass',
        ])->assertUnprocessable()->assertJsonPath('message', 'Ingresá el nombre de la casilla.');

        $this->postJson($url, [
            'confirmed' => true,
            'name' => '  Empresa  ',
            'host' => 'imap.example.com',
            'port' => 993,
            'encryption' => 'ssl',
            'username' => 'hola@example.com',
            'password' => 'secret-pass',
            'signature' => "  Saludos,\nAna  ",
            'user_id' => $owner->id,
        ])->assertCreated()->assertJsonPath('name', 'Empresa')->assertJsonPath('username', 'hola@example.com')
            ->assertJsonMissingPath('password');

        $mailbox = Mailbox::query()->sole();
        $this->assertSame($owner->current_team_id, $mailbox->team_id);
        $this->assertNull($mailbox->user_id);
        $this->assertSame('secret-pass', $mailbox->password);
        $this->assertSame('INBOX', $mailbox->folder);
        $this->assertSame('imap', $mailbox->protocol);
        $this->assertSame("Saludos,\nAna", $mailbox->signature);
    }
}
