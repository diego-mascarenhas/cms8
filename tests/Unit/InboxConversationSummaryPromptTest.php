<?php

namespace Tests\Unit;

use App\Services\InboxConversationSummaryService;
use ReflectionClass;
use Tests\TestCase;

class InboxConversationSummaryPromptTest extends TestCase
{
    public function test_the_digest_prompt_asks_for_bold_lines(): void
    {
        $instructions = (new ReflectionClass(InboxConversationSummaryService::class))
            ->getReflectionConstant('INSTRUCTIONS')
            ->getValue();

        $this->assertStringContainsString('**bold label**', $instructions);
        $this->assertStringContainsString('**Siguiente paso:**', $instructions);
        $this->assertStringContainsString('**Precio.**', $instructions);
    }
}
