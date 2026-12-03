<?php

namespace Tests\Feature\Api;

use App\Models\Module;
use App\Models\User;
use App\Services\CommercialDocumentInterpreter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShopBriefFromDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_a_document_becomes_an_order_brief(): void
    {
        [, , $token] = $this->adminWithShopModules();

        $this->mock(CommercialDocumentInterpreter::class, function ($mock): void
        {
            $mock->shouldReceive('interpret')
                ->once()
                ->andReturn([
                    'kind' => 'requisition',
                    'supplier_name' => null,
                    'currency' => null,
                    'lines' => [
                        [
                            'code' => '000107',
                            'name' => 'ASPARAGUS GREEN FRESH',
                            'cost' => null,
                            'quantity' => 3,
                            'unit' => 'u',
                            'barcode' => null,
                            'oem' => null,
                        ],
                        [
                            'code' => '',
                            'name' => 'PINEAPPLE FRESH',
                            'cost' => null,
                            'quantity' => 2,
                            'unit' => 'u',
                            'barcode' => null,
                            'oem' => null,
                        ],
                        [
                            'code' => '',
                            'name' => 'PLUM FRESH',
                            'cost' => null,
                            'quantity' => null,
                            'unit' => null,
                            'barcode' => null,
                            'oem' => null,
                        ],
                    ],
                ]);
        });

        $file = UploadedFile::fake()->create('pedido.txt', 12, 'text/plain');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/shop/orders/brief-from-document', [
                'file' => $file,
            ], [
                'Accept' => 'application/json',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.brief', '3 ASPARAGUS GREEN FRESH, 2 PINEAPPLE FRESH, PLUM FRESH')
            ->assertJsonPath('data.kind', 'requisition');
    }

    public function test_brief_from_document_requires_a_file(): void
    {
        [, , $token] = $this->adminWithShopModules();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/brief-from-document', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithShopModules(): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        foreach (['products', 'orders'] as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => ucfirst($key),
                    'icon' => 'shopping-cart',
                    'description' => $key,
                    'is_core' => false,
                    'status' => 1,
                ],
            );
        }

        $this->enableTeamModules($team, ['products', 'orders']);
        $token = $user->createToken('idoneo-shop-test')->plainTextToken;

        return [$user->fresh(), $team->fresh(), $token];
    }
}
