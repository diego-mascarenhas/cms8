<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactIntent;
use App\Models\ContactSentimentHistory;
use App\Models\User;
use App\Services\AssistantToolsService;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantSentimentToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            ContactSentimentSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_sentiment_summary_and_list_and_contact_detail(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $positive = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'Positiva',
            'email' => 'ana@example.test',
            'phone' => '34611111111',
            'status_id' => 1,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
        $negative = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Bruno',
            'surname' => 'Negativo',
            'email' => 'bruno@example.test',
            'phone' => '34622222222',
            'status_id' => 1,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        $buyId = (int) ContactIntent::query()->where('key', 'buy')->value('id');
        $cancelId = (int) ContactIntent::query()->where('key', 'cancel')->value('id');

        ContactSentimentHistory::query()->create([
            'contact_id' => $positive->id,
            'sentiment_id' => 4,
            'intent_id' => $buyId,
            'notes' => 'Ok',
        ]);
        ContactSentimentHistory::query()->create([
            'contact_id' => $negative->id,
            'sentiment_id' => 2,
            'intent_id' => $cancelId,
            'notes' => 'Molesto',
        ]);

        $this->actingAs($user);
        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $summary = $tools->execute('get_sentiment_summary', []);
        $this->assertStringContainsString('Positivo: 1', $summary);
        $this->assertStringContainsString('Negativo: 1', $summary);
        $this->assertStringContainsString('estado emocional', mb_strtolower($summary));

        $listed = $tools->execute('list_contacts_by_sentiment', ['sentiment' => 'Negativo']);
        $this->assertStringContainsString('Bruno Negativo', $listed);
        $this->assertStringNotContainsString('Ana Positiva', $listed);

        $intentSummary = $tools->execute('get_intent_summary', []);
        $this->assertStringContainsString('buy', $intentSummary);
        $this->assertStringContainsString('cancel', $intentSummary);

        $leadStatusId = (int) \App\Models\ContactStatus::query()->where('name', 'Lead')->value('id');
        $followStatusId = (int) \App\Models\ContactStatus::query()->where('name', 'En seguimiento')->value('id');
        $positive->forceFill(['status_id' => $leadStatusId])->save();
        $negative->forceFill(['status_id' => $followStatusId])->save();

        $pipeline = $tools->execute('list_pipeline_contacts', []);
        $this->assertStringContainsString('Ana Positiva', $pipeline);
        $this->assertStringContainsString('Lead', $pipeline);
        $this->assertStringContainsString('Bruno Negativo', $pipeline);
        $this->assertStringContainsString('En seguimiento', $pipeline);
        $this->assertStringContainsString('Comprar', $pipeline);
        $this->assertStringContainsString('Cancelar', $pipeline);

        $buyers = $tools->execute('list_contacts_by_intent', ['intent' => 'Comprar']);
        $this->assertStringContainsString('Ana Positiva', $buyers);
        $this->assertStringNotContainsString('Bruno Negativo', $buyers);

        $detail = $tools->execute('get_contact_detail', ['contact_id' => $positive->id]);
        $this->assertStringContainsString('Sentiment:', $detail);
        $this->assertStringContainsString('Positivo', $detail);
        $this->assertStringContainsString('Intent:', $detail);
        $this->assertStringContainsString('buy', $detail);
    }

    public function test_sentiment_tools_are_registered(): void
    {
        $names = array_map(
            fn (array $def) => (string) $def['name'],
            app(AssistantToolsService::class)->getDefinitions(),
        );

        $this->assertContains('get_sentiment_summary', $names);
        $this->assertContains('list_contacts_by_sentiment', $names);
        $this->assertContains('get_intent_summary', $names);
        $this->assertContains('list_contacts_by_intent', $names);
    }
}
