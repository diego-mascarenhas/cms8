<?php

namespace Tests\Feature;

use App\Enums\AssistantCapabilityRequestSource;
use App\Enums\AssistantCapabilityRequestStatus;
use App\Models\AssistantCapabilityRequest;
use App\Models\User;
use App\Services\AssistantCapabilityGapCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantCapabilityRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_list_capability_requests(): void
    {
        $admin = $this->makeAdminUser();

        $this->actingAs($admin)
            ->post(route('assistant-capability-request.store'), [
                'user_message' => 'Agrupá los leads por prefijo telefónico',
                'assistant_reply_excerpt' => 'No tengo una herramienta para eso',
                'category' => 'crm',
            ])
            ->assertRedirect(route('assistant-capability-request.index'));

        $this->assertDatabaseHas('assistant_capability_requests', [
            'user_message' => 'Agrupá los leads por prefijo telefónico',
            'source' => AssistantCapabilityRequestSource::Manual->value,
            'status' => AssistantCapabilityRequestStatus::New->value,
        ]);

        $this->actingAs($admin)
            ->get(route('assistant-capability-request.index'))
            ->assertOk()
            ->assertSee('Assistant capability backlog', false);
    }

    public function test_collaborator_cannot_access_capability_backlog(): void
    {
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('collaborator');

        $this->actingAs($user)
            ->get(route('assistant-capability-request.index'))
            ->assertDeniedForBrowser();
    }

    public function test_auto_capture_dedupes_by_normalized_message(): void
    {
        $admin = $this->makeAdminUser();
        $service = app(AssistantCapabilityGapCaptureService::class);

        $first = $service->captureFromAssistantReply(
            'Agrupá los leads por país',
            'No tengo una herramienta para agrupar por prefijo. Tendría que revisar uno por uno.',
            $admin->currentTeam->id,
            $admin->id,
        );
        $second = $service->captureFromAssistantReply(
            'agrupá  los leads   por país',
            'Unknown tool: inventada.',
            $admin->currentTeam->id,
            $admin->id,
        );

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(2, (int) $second->occurrence_count);
        $this->assertSame(1, AssistantCapabilityRequest::query()->count());
    }

    public function test_admin_can_update_status(): void
    {
        $admin = $this->makeAdminUser();
        $row = AssistantCapabilityRequest::query()->create([
            'team_id' => $admin->currentTeam->id,
            'user_id' => $admin->id,
            'user_message' => 'Reporte de facturas por provincia',
            'message_hash' => AssistantCapabilityRequest::hashMessage('Reporte de facturas por provincia'),
            'source' => AssistantCapabilityRequestSource::Manual,
            'status' => AssistantCapabilityRequestStatus::New,
            'occurrence_count' => 1,
        ]);

        $this->actingAs($admin)
            ->get(route('assistant-capability-request.show', $row))
            ->assertOk()
            ->assertSee('assets/vendor/libs/select2/select2.css', false)
            ->assertSee('id="status"', false)
            ->assertSee('select2 form-select', false);

        $this->actingAs($admin)
            ->put(route('assistant-capability-request.update', $row), [
                'status' => AssistantCapabilityRequestStatus::Planned->value,
                'category' => 'billing',
                'notes' => 'Priorizar Q2',
            ])
            ->assertRedirect(route('assistant-capability-request.show', $row));

        $this->assertSame(
            AssistantCapabilityRequestStatus::Planned,
            $row->fresh()->status,
        );
    }

    private function makeAdminUser(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }
}
