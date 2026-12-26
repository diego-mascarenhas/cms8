<?php

namespace Tests\Unit;

use App\Services\ReverseDns;
use PHPUnit\Framework\TestCase;

class ReverseDnsTest extends TestCase
{
    public function test_invalid_addresses_have_no_reverse_name(): void
    {
        $reverseDns = new ReverseDns;

        $this->assertNull($reverseDns->lookup(null));
        $this->assertNull($reverseDns->lookup(''));
        $this->assertNull($reverseDns->lookup('not-an-ip'));
    }
}
