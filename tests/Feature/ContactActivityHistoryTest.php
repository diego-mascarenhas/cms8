<?php

namespace Tests\Feature;

use App\Enums\ContactInteractionType;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\ContactSentimentHistory;
use App\Models\Module;
use App\Models\User;
use App\Support\ApplicationDateTime;
use Carbon\Carbon;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactActivityHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_activity_expands_from_the_channel_and_uses_relative_days(): void
    {
        app()->setLocale('es_ES');
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', config('app.timezone')));
        $this->seed([
            ContactStatusSeeder::class,
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactSentimentSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            [
                'name' => 'Contacts',
                'icon' => 'users',
                'description' => 'CRM contacts',
                'status' => 1,
            ],
        );

        $admin = User::factory()->withPersonalTeam()->create(['name' => 'Leticia Silvano']);
        $admin->assignRole('admin');
        $team = $admin->ownedTeams()->first();
        $team->enableModule('contacts');
        $admin->forceFill(['current_team_id' => $team->id])->save();

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Lidia',
            'surname' => 'Vinciguerra',
            'email' => 'lidia@example.test',
            'creator_id' => $admin->id,
            'responsible_id' => $admin->id,
            'status_id' => 1,
        ]);

        $interactionAt = Carbon::parse('2026-07-13 20:19:00', config('app.timezone'));
        ContactInteraction::query()->create([
            'contact_id' => $contact->id,
            'user_id' => $admin->id,
            'type' => ContactInteractionType::WhatsApp,
            'subject' => null,
            'body' => 'Hola Lidia, el mensaje completo de WhatsApp.',
            'occurred_at' => $interactionAt,
        ]);

        $sentimentAt = Carbon::parse('2026-07-14 06:20:00', config('app.timezone'));
        $sentiment = ContactSentimentHistory::query()->create([
            'contact_id' => $contact->id,
            'sentiment_id' => 4,
            'notes' => 'Nota emocional de julio',
        ]);
        $sentiment->forceFill([
            'created_at' => $sentimentAt,
            'updated_at' => $sentimentAt,
        ])->save();

        $interactionLabel = ApplicationDateTime::formatRelativeDay($interactionAt);
        $sentimentLabel = ApplicationDateTime::formatRelativeDay($sentimentAt);

        $this->actingAs($admin)
            ->get(route('contact.show', $contact->id))
            ->assertOk()
            ->assertDontSee('when-closed', false)
            ->assertDontSee('¿Deseas eliminar este contacto?', false)
            ->assertSee('interaction-body-chevron', false)
            ->assertSee('data-bs-target="#interaction-body-', false)
            ->assertSee('WhatsApp', false)
            ->assertSee($interactionLabel, false)
            ->assertSee('— Leticia Silvano', false)
            ->assertSee($sentimentLabel, false)
            ->assertSee('title="13 julio"', false)
            ->assertSee('title="14 julio"', false)
            ->assertDontSee('20:19', false)
            ->assertDontSee('06:20', false);
    }
}
