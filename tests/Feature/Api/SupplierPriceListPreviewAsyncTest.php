<?php

namespace Tests\Feature\Api;

use App\Jobs\InterpretSupplierPriceListPreviewJob;
use App\Models\Module;
use App\Models\User;
use App\Services\CommercialDocumentInterpreter;
use App\Services\DocumentOcrService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupplierPriceListPreviewAsyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);
    }

    public function test_a_photo_preview_returns_a_poll_token_and_then_the_lines(): void
    {
        [, $team, $token] = $this->adminWithShop();

        $this->mock(CommercialDocumentInterpreter::class, function ($mock): void
        {
            $mock->shouldReceive('interpret')
                ->once()
                ->andReturn([
                    'kind' => 'price_list',
                    'supplier_name' => 'Don Silvio',
                    'currency' => 'ARS',
                    'lines' => [
                        [
                            'code' => '',
                            'name' => 'Asado',
                            'cost' => 13890.0,
                            'quantity' => null,
                            'unit' => 'KG',
                            'barcode' => null,
                            'oem' => null,
                        ],
                    ],
                ]);
        });

        $start = $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/shop/supplier-price-lists/preview', [
                'file' => UploadedFile::fake()->image('lista-grande.jpg', 2400, 1800),
            ])
            ->assertOk()
            ->assertJsonPath('status', 'processing');

        $pollToken = (string) $start->json('poll_token');
        $this->assertNotSame('', $pollToken);

        $state = Cache::get(InterpretSupplierPriceListPreviewJob::cacheKey($pollToken));
        $this->assertSame('ready', $state['status'] ?? null);
        $this->assertSame((int) $team->id, (int) ($state['team_id'] ?? 0));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/shop/supplier-price-lists/preview/status?poll_token='.$pollToken)
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('data.supplier_name', 'Don Silvio')
            ->assertJsonPath('data.lines.0.name', 'Asado')
            ->assertJsonPath('data.lines.0.cost', 13890);
    }

    public function test_a_text_pdf_is_returned_without_waiting(): void
    {
        [, , $token] = $this->adminWithShop();

        $this->mock(DocumentOcrService::class, function ($mock): void
        {
            $mock->shouldReceive('extractTextFromLocalFile')->once()->andReturn("1101287\nALF.AGUILA\n\$1296,184");
        });
        $this->mock(CommercialDocumentInterpreter::class, function ($mock): void
        {
            $mock->shouldReceive('priceListFromText')->once()->andReturn([
                'kind' => 'price_list',
                'supplier_name' => 'Golomax',
                'currency' => 'ARS',
                'lines' => [[
                    'code' => '1101287',
                    'name' => 'ALF.AGUILA',
                    'cost' => 1296.18,
                    'quantity' => null,
                    'unit' => null,
                    'barcode' => '1101287',
                    'oem' => null,
                ]],
            ]);
            $mock->shouldReceive('interpret')->never();
        });

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->post('/api/shop/supplier-price-lists/preview', [
                'file' => UploadedFile::fake()->create('LISTA REVENTA 03.12.pdf', 40, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJsonPath('data.supplier_name', 'Golomax')
            ->assertJsonPath('data.lines.0.cost', 1296.18)
            ->assertJsonMissingPath('poll_token');
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithShop(): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        foreach (['products', 'stores', 'orders'] as $key)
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

        $this->enableTeamModules($team, ['products', 'stores', 'orders']);

        return [$user->fresh(), $team->fresh(), $user->createToken('shop-preview-async')->plainTextToken];
    }
}
