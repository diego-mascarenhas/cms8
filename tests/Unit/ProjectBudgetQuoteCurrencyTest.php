<?php

namespace Tests\Unit;

use App\Models\ExchangeRate;
use App\Models\Project;
use App\Services\ProjectBudgetSpecService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProjectBudgetQuoteCurrencyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function product_lines_convert_into_the_quote_currency(): void
    {
        ExchangeRate::query()->create([
            'base_currency' => 'USD',
            'target_currency' => 'ARS',
            'rate' => 1000,
            'date' => now()->toDateString(),
            'fetched_at' => now(),
        ]);

        $service = new ProjectBudgetSpecService;
        $project = new Project([
            'discount' => 0,
            'price' => null,
            'name' => 'Pedido',
            'data' => [
                'quote_finalized' => true,
                'quote_currency' => 'ARS',
                'token_include' => false,
                'suggested_tasks' => [[
                    'title' => 'Armado',
                    'included' => true,
                    'estimated_hours' => 1,
                    'unit_price' => 135,
                ]],
                'quote_products' => [[
                    'name' => 'Nalga',
                    'code' => 'NAL-1',
                    'quantity' => 2,
                    'unit_price' => 10,
                    'currency' => 'USD',
                ]],
            ],
        ]);

        $preview = $service->publicPreview($project);

        $this->assertSame('ARS', $preview['quote_currency']);
        $this->assertSame('135,00 ARS', $preview['rows'][0]['labor']);
        $this->assertSame('10.000,00 ARS', $preview['product_rows'][0]['unit_price']);
        $this->assertSame('20.000,00 ARS', $preview['product_rows'][0]['line_total']);
        $this->assertStringContainsString('20.000,00 ARS', $preview['totals']['products']);

        $stored = $service->hydrateProjectBudgetData($project->data);
        $this->assertSame(10000.0, $stored['quote_products'][0]['unit_price']);
        $this->assertSame('ARS', $stored['quote_products'][0]['currency']);
        $this->assertSame(135.0, $stored['suggested_tasks'][0]['unit_price']);
    }
}
