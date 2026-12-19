<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Contact;
use App\Models\ContactSentimentHistory;
use App\Models\Country;
use App\Models\Module;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactUpdateApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_show_includes_intent_and_whatsapp_avatar_fields(): void
    {
        [$user, $contact] = $this->adminContact();
        $this->seed(ContactSentimentSeeder::class);
        ContactSentimentHistory::query()->create([
            'contact_id' => $contact->id,
            'sentiment_id' => 4,
            'intent_id' => 1,
            'notes' => 'Quiere comprar',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('contact')->plainTextToken)
            ->getJson('/api/contacts/'.$contact->id)
            ->assertOk()
            ->assertJsonPath('data.sentiment.name', 'Positivo')
            ->assertJsonPath('data.intent.name', 'Comprar')
            ->assertJsonPath('data.country', 32)
            ->assertJsonPath('data.whatsapp_avatar_url', null);
    }

    public function test_staff_can_update_a_contact_from_the_api(): void
    {
        [$user, $contact, $team] = $this->adminContact();
        $module = Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            ['name' => 'Contacts', 'description' => 'Contacts', 'is_core' => 1, 'status' => 1, 'order' => 0],
        );
        $category = Category::query()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Referido',
            'status' => 1,
            'order' => 0,
        ]);
        $token = $user->createToken('contact')->plainTextToken;

        $this->putJson('/api/contacts/'.$contact->id, [
            'name' => 'Luis',
            'email' => 'luis@example.test',
        ])->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/contacts/'.$contact->id, [
                'name' => 'Luis',
                'surname' => 'Nuevo',
                'email' => 'Luis@Example.test',
                'phone' => '+54 11 5555 0101',
                'country' => 32,
                'category_ids' => [$category->id],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Luis')
            ->assertJsonPath('data.email', 'luis@example.test')
            ->assertJsonPath('data.categories.0.id', $category->id);

        $this->assertDatabaseHas('contacts', [
            'id' => $contact->id,
            'name' => 'Luis',
            'surname' => 'Nuevo',
            'email' => 'luis@example.test',
            'phone' => 541155550101,
            'country' => 32,
        ]);
    }

    public function test_growhit_staff_can_read_and_update_a_lead(): void
    {
        [$user, $contact] = $this->adminContact();
        $token = $user->createToken('game')->plainTextToken;
        $scope = '?gameUser='.$user->id.'&gameTeam='.$user->current_team_id;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/growhit-game/operations/leads/'.$contact->id.$scope)
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/growhit-game/operations/leads/'.$contact->id.$scope, [
                'confirmed' => true,
                'name' => 'Ana Maria',
                'email' => 'ana@acme.test',
                'country' => 32,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ana Maria');
    }

    /**
     * @return array{0: User, 1: Contact, 2: Team}
     */
    private function adminContact(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed(ContactStatusSeeder::class);
        $this->seed(LanguageSeeder::class);

        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        Country::query()->updateOrCreate(
            ['id' => 32],
            ['name' => 'Argentina', 'code' => 'AR'],
        );

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'Gil',
            'email' => 'ana@acme.test',
            'country' => 32,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        return [$user, $contact, $team];
    }
}
