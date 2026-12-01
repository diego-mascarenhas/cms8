<?php

namespace Tests\Feature;

use App\Enums\AdPlatform;
use App\Models\AdPlatformConnection;
use App\Models\Module;
use App\Models\PaidAdCampaign;
use App\Models\PaidAdCampaignPlatform;
use App\Models\PaidAdMetricSnapshot;
use App\Models\Team;
use App\Models\User;
use App\Services\AssistantToolsService;
use App\Support\AssistantAdsChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantPaidAdToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_draft_on_google_ads_and_chatgpt(): void
    {
        $user = $this->createAdminWithAds();
        AdPlatformConnection::factory()->create([
            'team_id' => $user->currentTeam->id,
            'user_id' => $user->id,
            'platform' => AdPlatform::GoogleAds,
        ]);
        AdPlatformConnection::factory()->create([
            'team_id' => $user->currentTeam->id,
            'user_id' => $user->id,
            'platform' => AdPlatform::ChatGpt,
        ]);

        $out = $this->assistantTools($user)->execute('create_paid_ad', [
            'platforms' => 'Google Ads y ChatGPT',
            'name' => 'Demo de marzo',
            'objective' => 'leads',
            'budget_amount' => 20,
            'headline' => 'Probá el producto',
            'body' => 'Una demo de 20 minutos.',
            'url' => 'https://example.com/demo',
        ]);

        $this->assertStringContainsString('Anuncio en borrador: Demo de marzo', $out);
        $this->assertStringContainsString('Google Ads y ChatGPT', $out);
        $this->assertStringContainsString('No está publicado', $out);

        $campaign = PaidAdCampaign::query()->where('team_id', $user->currentTeam->id)->first();
        $this->assertNotNull($campaign);
        $this->assertSame('draft', $campaign->status->value);
        $this->assertSame('leads', $campaign->objective->value);
        $this->assertSame('Probá el producto', $campaign->creative['headline'] ?? null);
        $this->assertEqualsCanonicalizing(
            ['google_ads', 'chatgpt'],
            $campaign->platforms()->pluck('platform')->map(fn ($platform) => $platform->value)->all(),
        );
    }

    public function test_metrics_include_an_analytics_chart_for_the_chosen_platform(): void
    {
        $user = $this->createAdminWithAds();
        $google = $this->platform($user, AdPlatform::GoogleAds);
        $chatgpt = $this->platform($user, AdPlatform::ChatGpt);

        PaidAdMetricSnapshot::factory()->create([
            'paid_ad_campaign_platform_id' => $google->id,
            'date' => now()->toDateString(),
            'impressions' => 100,
            'clicks' => 10,
            'spend' => 5,
        ]);
        PaidAdMetricSnapshot::factory()->create([
            'paid_ad_campaign_platform_id' => $chatgpt->id,
            'date' => now()->toDateString(),
            'impressions' => 80,
            'clicks' => 4,
            'spend' => 3,
        ]);

        $out = $this->assistantTools($user)->execute('get_paid_ad_metrics', [
            'platforms' => 'AddWords',
            'days' => 7,
        ]);

        $this->assertStringContainsString('Clics: 10', $out);
        $this->assertStringContainsString('Impresiones: 100', $out);
        $this->assertStringContainsString(AssistantAdsChart::PREFIX, $out);
        $this->assertStringContainsString('"name":"Clics"', $out);

        $reply = AssistantAdsChart::appendToReply('Así van los anuncios.', [[
            'name' => 'get_paid_ad_metrics',
            'result' => $out,
        ]]);

        $this->assertStringContainsString('```ads-chart', $reply);
        $this->assertStringNotContainsString(AssistantAdsChart::PREFIX, $reply);
    }

    private function platform(User $user, AdPlatform $platform): PaidAdCampaignPlatform
    {
        $campaign = PaidAdCampaign::factory()->create([
            'team_id' => $user->currentTeam->id,
            'created_by' => $user->id,
        ]);
        $connection = AdPlatformConnection::factory()->create([
            'team_id' => $user->currentTeam->id,
            'user_id' => $user->id,
            'platform' => $platform,
        ]);

        return PaidAdCampaignPlatform::factory()->create([
            'paid_ad_campaign_id' => $campaign->id,
            'ad_platform_connection_id' => $connection->id,
            'platform' => $platform,
        ]);
    }

    private function assistantTools(User $user): AssistantToolsService
    {
        $this->actingAs($user);
        $service = app(AssistantToolsService::class);
        $service->clearRequestContext();
        $service->setRequestContext($user->id, (int) $user->currentTeam->id, null);

        return $service;
    }

    private function createAdminWithAds(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->current_team_id = $team->id;
        $user->save();
        $user->assignRole($role);

        Module::query()->firstOrCreate(
            ['key' => 'paid_ads'],
            [
                'name' => 'Paid Ads',
                'icon' => 'target-arrow',
                'description' => 'Paid advertising campaigns',
                'is_core' => false,
                'status' => 1,
            ],
        );
        $user->currentTeam->enableModule('paid_ads');

        return $user->refresh();
    }
}
