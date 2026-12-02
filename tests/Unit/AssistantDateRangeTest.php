<?php

namespace Tests\Unit;

use App\Support\AssistantDateRange;
use PHPUnit\Framework\TestCase;

class AssistantDateRangeTest extends TestCase
{
    public function test_normalize_swaps_inverted_bounds(): void
    {
        [$from, $to] = AssistantDateRange::normalize('2026-03-10', '2026-03-01');

        $this->assertSame('2026-03-01', $from);
        $this->assertSame('2026-03-10', $to);
    }

    public function test_label_for_single_day_and_range(): void
    {
        $this->assertSame(' created on 2026-03-01', AssistantDateRange::label('2026-03-01', '2026-03-01'));
        $this->assertSame(' issued 2026-03-01..2026-03-05', AssistantDateRange::label('2026-03-01', '2026-03-05', 'issued'));
        $this->assertSame('', AssistantDateRange::label(null, null));
    }

    public function test_has_bounds_and_parse(): void
    {
        $this->assertTrue(AssistantDateRange::hasBounds('2026-01-01', null));
        $this->assertFalse(AssistantDateRange::hasBounds(' ', ''));
        $this->assertSame('2026-01-02', AssistantDateRange::parse('2026-01-02'));
        $this->assertNull(AssistantDateRange::parse('not-a-date'));
    }

    public function test_created_schema_properties_include_keys(): void
    {
        $props = AssistantDateRange::createdSchemaProperties('contactos');

        $this->assertArrayHasKey('created_from', $props);
        $this->assertArrayHasKey('created_to', $props);
        $this->assertStringContainsString('contactos', $props['created_from']['description']);
    }
}
