<?php

namespace Tests\Unit\Support;

use App\Support\ClientHeadlineMetrics;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClientHeadlineMetricsTest extends TestCase
{
    #[Test]
    public function payment_method_card_leaves_value_blank_when_unknown(): void
    {
        $cards = ClientHeadlineMetrics::cards(new Collection, new Collection);

        $payment = collect($cards)->firstWhere('kicker', 'Medio de pago');

        $this->assertNotNull($payment);
        $this->assertSame('', $payment['value']);
        $this->assertStringNotContainsString('—', $payment['value']);
    }
}
