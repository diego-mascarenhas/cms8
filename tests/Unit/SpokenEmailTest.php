<?php

namespace Tests\Unit;

use App\Support\SpokenEmail;
use PHPUnit\Framework\TestCase;

class SpokenEmailTest extends TestCase
{
    public function test_it_keeps_a_normal_email(): void
    {
        $this->assertSame('diego@icloud.com', SpokenEmail::normalize(' Diego@iCloud.com '));
    }

    public function test_it_rebuilds_an_email_dictated_in_spanish(): void
    {
        $this->assertSame('diego@icloud.com', SpokenEmail::normalize('diego arroba icloud punto com'));
        $this->assertSame('diego.mascarenhas@icloud.com', SpokenEmail::normalize('diego punto mascarenhas arroba icloud punto com'));
        $this->assertSame('diego.mascarenhas@icloud.com', SpokenEmail::normalize('diego.mascarenhas arroba icloud.com'));
        $this->assertSame('diego@icloud.com', SpokenEmail::normalize('diego @ icloud.com'));
        $this->assertSame('diego@icloud.com', SpokenEmail::normalize('diego@icloud,com'));
        $this->assertSame('diego@icloud.com', SpokenEmail::normalize('diego@icloud.com.'));
    }

    public function test_it_returns_null_for_an_empty_value(): void
    {
        $this->assertNull(SpokenEmail::normalize(''));
        $this->assertNull(SpokenEmail::normalize(null));
    }
}
