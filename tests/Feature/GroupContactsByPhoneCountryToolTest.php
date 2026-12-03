<?php

namespace Tests\Feature;

use App\Models\AssistantToolInvocation;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\User;
use App\Services\AssistantToolsService;
use App\Support\PhoneCallingCode;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GroupContactsByPhoneCountryToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            LanguageSeeder::class,
            CountrySeeder::class,
            ContactStatusSeeder::class,
        ]);
    }

    public function test_phone_calling_code_resolves_common_prefixes(): void
    {
        $this->assertSame('34', PhoneCallingCode::resolve('+34 612 345 678')['code'] ?? null);
        $this->assertSame('54', PhoneCallingCode::resolve('5491112345678')['code'] ?? null);
        $this->assertNull(PhoneCallingCode::resolve(''));
        $this->assertNull(PhoneCallingCode::resolve(null));
    }

    public function test_tool_groups_leads_by_calling_code_and_records_invocation(): void
    {
        $user = $this->makeAdminUser();
        $teamId = (int) $user->currentTeam->id;
        $lead = ContactStatus::query()->where('name', 'Lead')->firstOrFail();

        $this->makeContact($teamId, $user->id, $lead->id, 'Ana', 'ES', '+34612345678');
        $this->makeContact($teamId, $user->id, $lead->id, 'Bruno', 'AR', '5491112345678');
        $this->makeContact($teamId, $user->id, $lead->id, 'Carla', 'AR2', '+54 9 11 5555-4444');
        $this->makeContact($teamId, $user->id, $lead->id, 'Diego', 'NoPhone', null);

        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, $teamId, null, null);

        $result = $tools->execute('group_contacts_by_phone_country', [
            'contact_status_name' => 'Lead',
        ]);

        $this->assertStringContainsString('+54 Argentina', $result);
        $this->assertStringContainsString('+34 Spain', $result);
        $this->assertStringContainsString('unknown', $result);
        $this->assertStringContainsString('2 (', $result);

        $this->assertDatabaseHas('assistant_tool_invocations', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'tool_name' => 'group_contacts_by_phone_country',
            'success' => true,
        ]);
        $this->assertSame(1, AssistantToolInvocation::query()->count());
    }

    public function test_tool_is_registered_in_definitions(): void
    {
        $names = collect(app(AssistantToolsService::class)->getDefinitions())
            ->pluck('name')
            ->all();

        $this->assertContains('group_contacts_by_phone_country', $names);
    }

    private function makeAdminUser(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }

    private function makeContact(
        int $teamId,
        int $creatorId,
        int $statusId,
        string $name,
        string $surname,
        ?string $phone,
    ): Contact {
        return Contact::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'creator_id' => $creatorId,
            'responsible_id' => $creatorId,
            'name' => $name,
            'surname' => $surname,
            'phone' => $phone,
            'status_id' => $statusId,
        ]);
    }
}
