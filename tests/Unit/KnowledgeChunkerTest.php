<?php

namespace Tests\Unit;

use App\Services\Knowledge\KnowledgeChunker;
use Tests\TestCase;

class KnowledgeChunkerTest extends TestCase
{
    public function test_short_text_is_a_single_chunk(): void
    {
        $chunks = (new KnowledgeChunker)->chunk('Hello knowledge', 200, 20);

        $this->assertSame(['Hello knowledge'], $chunks);
    }

    public function test_long_text_splits_with_overlap(): void
    {
        $text = str_repeat('alpha ', 80);
        $chunks = (new KnowledgeChunker)->chunk($text, 200, 40);

        $this->assertGreaterThan(1, count($chunks));
        $this->assertSame(200, mb_strlen($chunks[0]));
    }

    public function test_empty_text_returns_no_chunks(): void
    {
        $this->assertSame([], (new KnowledgeChunker)->chunk('   '));
    }
}
