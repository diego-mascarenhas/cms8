<?php

namespace App\Support;

use Laravel\Ai\AiManager;
use Laravel\Ai\Exceptions\FailoverableException;
use RuntimeException;
use Throwable;

/**
 * Resolves the AI provider (and failover chain) for a given task from config,
 * so services declare *what* they do instead of hardcoding a provider.
 *
 * Usage:
 *   $agent->prompt($text, [], AiTasks::provider('insight'), AiTasks::model('insight'));
 *
 * When a failover chain is configured, laravel/ai automatically falls over to
 * the next provider if the primary throws a FailoverableException (overloaded
 * or rate limited). Providers without an API key are skipped.
 */
class AiTasks
{
    /**
     * The provider argument to pass to Agent::prompt() for a task: a single
     * provider string when no failover is configured, or an ordered array
     * [primary, ...failover] when it is.
     *
     * @return string|array<int, string>
     */
    public static function provider(string $task): string|array
    {
        $chain = self::providerChain($task);

        if ($chain === [])
        {
            return self::configuredPrimary($task);
        }

        return count($chain) === 1 ? $chain[0] : $chain;
    }

    /**
     * Resolve the model for a task. Aliases cheapest, default, and smartest
     * map to the selected provider's matching text model.
     */
    public static function model(string $task): ?string
    {
        $chain = self::providerChain($task);
        $provider = $chain[0] ?? self::configuredPrimary($task);
        $configured = config("ai.tasks.{$task}.model")
            ?? config('ai.default_task_model', 'cheapest');

        return self::resolveModel($provider, $configured);
    }

    /**
     * Model for /ai/complete: an explicit request wins, then the module
     * override, then the assistant task default.
     */
    public static function completionModel(string $moduleKey, ?string $requestedModel = null): ?string
    {
        $provider = self::completionProviderName();
        $requested = is_string($requestedModel) ? trim($requestedModel) : '';
        if ($requested !== '')
        {
            return self::resolveModel($provider, $requested) ?? self::model('assistant');
        }

        $moduleModel = config('ai.completion_modules.'.strtolower(trim($moduleKey)).'.model');
        if (is_string($moduleModel) && trim($moduleModel) !== '')
        {
            return self::resolveModel($provider, $moduleModel) ?? self::model('assistant');
        }

        return self::model('assistant');
    }

    public static function isAllowedCompletionModel(string $model): bool
    {
        $model = trim($model);
        if ($model === '')
        {
            return false;
        }

        if (in_array(strtolower($model), ['cheapest', 'default', 'smartest'], true))
        {
            return true;
        }

        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,118}$/', $model);
    }

    /**
     * Ask the task's provider, then the configured backups.
     * An invalid API key is treated like an overload: the next provider is tried.
     */
    public static function prompt(object $agent, string $prompt, int $timeout, string $task = 'assistant', ?string $model = null): mixed
    {
        $providers = self::provider($task);
        $providers = is_array($providers) ? array_values($providers) : [$providers];
        $model = is_string($model) && trim($model) !== '' ? trim($model) : self::model($task);
        $last = null;

        foreach ($providers as $index => $provider)
        {
            try
            {
                return $agent->prompt(
                    $prompt,
                    [],
                    $provider,
                    $index === 0 ? $model : null,
                    $timeout,
                );
            } catch (Throwable $exception)
            {
                $last = $exception;
                $hasBackup = $index < count($providers) - 1;

                if (! $hasBackup || ! self::canFailOver($exception))
                {
                    throw $exception;
                }
            }
        }

        throw $last ?? new RuntimeException('AI request failed.');
    }

    public static function canFailOver(Throwable $exception): bool
    {
        if ($exception instanceof FailoverableException)
        {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'authentication_error')
            || str_contains($message, 'invalid api key')
            || str_contains($message, 'invalid x-api-key')
            || str_contains($message, '[401]');
    }

    /**
     * @return list<string>
     */
    private static function providerChain(string $task): array
    {
        $primary = self::configuredPrimary($task);
        $failover = config("ai.tasks.{$task}.failover");
        if ($failover === null)
        {
            $failover = config('ai.tasks_failover', []);
        }

        $failover = is_array($failover)
            ? array_values(array_filter(array_map('strval', $failover), fn (string $p): bool => $p !== '' && $p !== $primary))
            : [];

        $candidates = array_merge([$primary], $failover);

        return array_values(array_filter($candidates, fn (string $p): bool => self::hasProviderKey($p)));
    }

    private static function configuredPrimary(string $task): string
    {
        return (string) (
            config("ai.tasks.{$task}.provider")
            ?? config('ai.default_task_provider', 'anthropic')
        );
    }

    private static function hasProviderKey(string $provider): bool
    {
        $key = config("ai.providers.{$provider}.key");

        return is_string($key) && trim($key) !== '';
    }

    private static function completionProviderName(): string
    {
        $chain = self::providerChain('assistant');

        return $chain[0] ?? self::configuredPrimary('assistant');
    }

    private static function resolveModel(string $provider, mixed $configuredModel): ?string
    {
        $model = is_string($configuredModel) ? trim($configuredModel) : null;
        if ($model === null || $model === '')
        {
            return null;
        }

        $alias = strtolower($model);
        if (! in_array($alias, ['cheapest', 'default', 'smartest'], true))
        {
            return $model;
        }

        try
        {
            $textProvider = app(AiManager::class)->textProvider($provider);
            $resolved = match ($alias)
            {
                'cheapest' => $textProvider->cheapestTextModel(),
                'smartest' => $textProvider->smartestTextModel(),
                default => $textProvider->defaultTextModel(),
            };

            return is_string($resolved) && trim($resolved) !== '' ? trim($resolved) : null;
        } catch (\Throwable)
        {
            return null;
        }
    }
}
