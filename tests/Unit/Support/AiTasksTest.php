<?php

namespace Tests\Unit\Support;

use App\Support\AiTasks;
use Tests\TestCase;

class AiTasksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.default_task_provider' => 'anthropic',
            'ai.default_task_model' => 'cheapest',
            'ai.tasks_failover' => ['openai'],
            'ai.tasks.assistant.provider' => 'anthropic',
            'ai.tasks.assistant.model' => 'cheapest',
            'ai.tasks.assistant.failover' => null,
            'ai.tasks.sentiment.provider' => 'deepseek',
            'ai.tasks.summary.provider' => 'deepseek',
            'ai.tasks.shop.provider' => 'deepseek',
            'ai.tasks.image.provider' => 'openai',
            'ai.providers.anthropic.key' => 'test-anthropic',
            'ai.providers.openai.key' => 'test-openai',
            'ai.providers.deepseek.key' => 'test-deepseek',
        ]);
    }

    public function test_assistant_uses_anthropic_with_openai_failover(): void
    {
        $this->assertSame(['anthropic', 'openai'], AiTasks::provider('assistant'));
        $this->assertSame('claude-haiku-4-5-20251001', AiTasks::model('assistant'));
    }

    public function test_insight_stays_on_haiku_with_openai_failover(): void
    {
        $this->assertSame(['anthropic', 'openai'], AiTasks::provider('insight'));
        $this->assertSame('claude-haiku-4-5-20251001', AiTasks::model('insight'));
    }

    public function test_dumb_tasks_use_deepseek_with_openai_failover(): void
    {
        foreach (['sentiment', 'summary', 'shop'] as $task)
        {
            $this->assertSame(['deepseek', 'openai'], AiTasks::provider($task), $task);
            $this->assertSame('deepseek-chat', AiTasks::model($task), $task);
        }
    }

    public function test_image_task_stays_on_openai(): void
    {
        $this->assertSame('openai', AiTasks::provider('image'));
    }

    public function test_skips_deepseek_when_api_key_is_missing(): void
    {
        config(['ai.providers.deepseek.key' => '']);

        $this->assertSame('openai', AiTasks::provider('sentiment'));
    }

    public function test_uses_explicit_model_when_configured(): void
    {
        config(['ai.tasks.assistant.model' => 'claude-sonnet-4-6']);

        $this->assertSame('claude-sonnet-4-6', AiTasks::model('assistant'));
    }

    public function test_smartest_alias_resolves_to_the_provider_smartest_model(): void
    {
        config(['ai.tasks.assistant.model' => 'smartest']);

        $this->assertSame('claude-opus-4-6', AiTasks::model('assistant'));
    }

    public function test_proposals_challenges_and_innovation_default_to_the_smartest_model(): void
    {
        $this->assertSame('smartest', config('ai.completion_modules.proposals.model'));
        $this->assertSame('smartest', config('ai.completion_modules.challenges.model'));
        $this->assertSame('smartest', config('ai.completion_modules.innovation.model'));
        $this->assertNull(config('ai.completion_modules.website.model'));
        $this->assertSame('claude-opus-4-6', AiTasks::completionModel('proposals'));
        $this->assertSame('claude-opus-4-6', AiTasks::completionModel('challenges'));
        $this->assertSame('claude-opus-4-6', AiTasks::completionModel('innovation'));
        $this->assertSame('claude-haiku-4-5-20251001', AiTasks::completionModel('website'));
    }

    public function test_completion_model_uses_the_module_override(): void
    {
        config([
            'ai.completion_modules.proposals.model' => 'smartest',
            'ai.completion_modules.challenges.model' => 'claude-sonnet-4-6',
        ]);

        $this->assertSame('claude-opus-4-6', AiTasks::completionModel('proposals'));
        $this->assertSame('claude-sonnet-4-6', AiTasks::completionModel('challenges'));
        $this->assertSame('claude-haiku-4-5-20251001', AiTasks::completionModel('website'));
    }

    public function test_completion_model_prefers_the_requested_model(): void
    {
        config(['ai.completion_modules.proposals.model' => 'smartest']);

        $this->assertSame(
            'claude-sonnet-4-6',
            AiTasks::completionModel('proposals', 'claude-sonnet-4-6'),
        );
        $this->assertSame(
            'claude-opus-4-6',
            AiTasks::completionModel('proposals', 'smartest'),
        );
    }

    public function test_allowed_completion_models_include_aliases_and_ids(): void
    {
        $this->assertTrue(AiTasks::isAllowedCompletionModel('smartest'));
        $this->assertTrue(AiTasks::isAllowedCompletionModel('claude-sonnet-4-6'));
        $this->assertFalse(AiTasks::isAllowedCompletionModel('not a model'));
        $this->assertFalse(AiTasks::isAllowedCompletionModel(''));
    }

    public function test_anthropic_default_text_model_is_haiku(): void
    {
        $this->assertSame(
            'claude-haiku-4-5-20251001',
            config('ai.providers.anthropic.models.text.default'),
        );
    }

    public function test_prompt_uses_the_backup_when_the_primary_key_is_rejected(): void
    {
        $agent = new class
        {
            /** @var list<string> */
            public array $calls = [];

            public function prompt(string $prompt, array $attachments, string $provider, ?string $model, int $timeout): object
            {
                $this->calls[] = $provider;

                if ($provider === 'anthropic')
                {
                    throw new \RuntimeException('Anthropic Error [401]: authentication_error - API key is invalid.');
                }

                return (object) ['text' => 'lectura'];
            }
        };

        $response = AiTasks::prompt($agent, 'contexto', 60, 'assistant');

        $this->assertSame('lectura', $response->text);
        $this->assertSame(['anthropic', 'openai'], $agent->calls);
    }

    public function test_prompt_uses_the_override_model_on_the_primary_provider(): void
    {
        $agent = new class
        {
            public ?string $model = null;

            public function prompt(string $prompt, array $attachments, string $provider, ?string $model, int $timeout): object
            {
                $this->model = $model;

                return (object) ['text' => 'ok'];
            }
        };

        AiTasks::prompt($agent, 'contexto', 60, 'assistant', 'claude-opus-4-6');

        $this->assertSame('claude-opus-4-6', $agent->model);
    }
}
