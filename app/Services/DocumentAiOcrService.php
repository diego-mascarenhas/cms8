<?php

namespace App\Services;

use App\Helpers\AssistantSparePartNote;
use App\Models\Module;
use App\Models\TokenUsageLog;
use App\Services\Billing\BilledUsage;
use App\Support\AiTasks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\AiManager;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;

use function Laravel\Ai\agent;

class DocumentAiOcrService
{
    public const MAX_IMAGE_EDGE = 1600;

    public function extractTextFromLocalFile(string $absolutePath, ?int $teamId = null, ?string $originalName = null): ?string
    {
        return $this->extractWithUsage($absolutePath, $teamId, $originalName)['text'];
    }

    /**
     * @return array{text: ?string, usage: ?array{model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    public function extractWithUsage(string $absolutePath, ?int $teamId = null, ?string $originalName = null): array
    {
        if (! is_file($absolutePath))
        {
            return ['text' => null, 'usage' => null];
        }

        $prepared = $this->prepareImageForVision($absolutePath, $originalName);
        $ocrPrompt = 'Extract all visible text from this document or spare-part photo. Return only plain text, preserving line breaks. Include brand names, part numbers, OEM codes, prices, and references exactly as printed. If no readable text is visible, return an empty response with no explanation.';

        try
        {
            return $this->promptFile(
                $prepared['path'],
                'You are an OCR engine. Return only extracted text. Never apologize or chat. If there is no text, return nothing.',
                $ocrPrompt,
                $teamId,
                $prepared['name'],
            );
        } finally
        {
            $this->forgetPreparedImage($prepared);
        }
    }

    /**
     * Ask the vision OCR model, then its failover, with the file attached.
     */
    public function completeWithFile(
        string $absolutePath,
        string $instructions,
        string $prompt,
        ?int $teamId = null,
        ?string $originalName = null,
    ): string {
        $prepared = $this->prepareImageForVision($absolutePath, $originalName);

        try
        {
            return $this->completeFromResult($this->promptFile(
                $prepared['path'],
                $instructions,
                $prompt,
                $teamId,
                $prepared['name'],
            ));
        } finally
        {
            $this->forgetPreparedImage($prepared);
        }
    }

    /**
     * Shrink heavy photos before vision OCR so large price-list screenshots finish in time.
     *
     * @return array{path: string, name: string, temporary: bool}
     */
    public function prepareImageForVision(string $absolutePath, ?string $originalName = null): array
    {
        $name = is_string($originalName) && trim($originalName) !== ''
            ? basename($originalName)
            : basename($absolutePath);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true))
        {
            return ['path' => $absolutePath, 'name' => $name, 'temporary' => false];
        }

        $info = @getimagesize($absolutePath);
        $width = is_array($info) ? (int) ($info[0] ?? 0) : 0;
        $height = is_array($info) ? (int) ($info[1] ?? 0) : 0;
        $bytes = (int) (@filesize($absolutePath) ?: 0);
        $needsShrink = $width > self::MAX_IMAGE_EDGE
            || $height > self::MAX_IMAGE_EDGE
            || $bytes > 500 * 1024;

        if (! $needsShrink)
        {
            return ['path' => $absolutePath, 'name' => $name, 'temporary' => false];
        }

        try
        {
            $temporary = tempnam(sys_get_temp_dir(), 'ocr-img');
            if ($temporary === false)
            {
                return ['path' => $absolutePath, 'name' => $name, 'temporary' => false];
            }

            $path = $temporary.'.jpg';
            rename($temporary, $path);
            Image::load($absolutePath)
                ->fit(Fit::Max, self::MAX_IMAGE_EDGE, self::MAX_IMAGE_EDGE)
                ->quality(80)
                ->save($path);

            $base = pathinfo($name, PATHINFO_FILENAME) ?: 'lista';

            return [
                'path' => $path,
                'name' => $base.'.jpg',
                'temporary' => true,
            ];
        } catch (\Throwable $e)
        {
            Log::warning('AI OCR image resize failed', [
                'error' => $e->getMessage(),
                'path' => $absolutePath,
            ]);

            return ['path' => $absolutePath, 'name' => $name, 'temporary' => false];
        }
    }

    /**
     * @param  array{path: string, name: string, temporary: bool}  $prepared
     */
    private function forgetPreparedImage(array $prepared): void
    {
        if (! ($prepared['temporary'] ?? false))
        {
            return;
        }

        $path = (string) ($prepared['path'] ?? '');
        if ($path !== '' && is_file($path))
        {
            @unlink($path);
        }
    }

    /**
     * Same invoice vision model, without attaching a file. Spreadsheet text uses this.
     */
    public function complete(string $instructions, string $prompt, ?int $teamId = null): string
    {
        return $this->completeFromResult($this->promptModel($instructions, $prompt, null, $teamId));
    }

    /**
     * @param  array{text: ?string, usage: ?array{model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}}  $result
     */
    private function completeFromResult(array $result): string
    {
        $text = trim((string) ($result['text'] ?? ''));
        if ($text === '')
        {
            throw new \RuntimeException(__('The file could not be read.'));
        }

        return $text;
    }

    /**
     * @return array{text: ?string, usage: ?array{model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    private function promptFile(
        string $absolutePath,
        string $instructions,
        string $prompt,
        ?int $teamId,
        ?string $originalName = null,
    ): array {
        if (! is_file($absolutePath))
        {
            return ['text' => null, 'usage' => null];
        }

        return $this->promptModel($instructions, $prompt, $absolutePath, $teamId, $originalName);
    }

    /**
     * @return array{text: ?string, usage: ?array{model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    private function promptModel(
        string $instructions,
        string $prompt,
        ?string $absolutePath,
        ?int $teamId,
        ?string $originalName = null,
    ): array {
        $attempts = [$this->providerAndModel($this->resolveOcrModel())];
        $failover = $this->resolveOcrFailoverModel();
        $failoverAttempt = $failover !== '' ? $this->providerAndModel($failover) : null;
        if ($failoverAttempt !== null && $failoverAttempt !== $attempts[0])
        {
            $attempts[] = $failoverAttempt;
        }

        $lastError = null;
        foreach ($attempts as $index => $attempt)
        {
            if ($teamId)
            {
                app(\App\Services\Billing\AiWallet::class)->assertCanSpend($teamId);
            }
            try
            {
                $attachments = [];
                if ($absolutePath !== null)
                {
                    $attachments[] = $this->uploadedFileFromPath($absolutePath, $originalName);
                }
                $ocrAgent = agent(
                    instructions: $instructions,
                    messages: [],
                    tools: [],
                );
                $timeout = max(60, (int) config('ai.ocr_timeout', 120));
                $response = $ocrAgent->prompt(
                    $prompt,
                    $attachments,
                    $attempt['provider'],
                    $attempt['model'],
                    $timeout,
                );
                $text = trim((string) ($response->text ?? ''));
                $this->logTokenUsage($response, $teamId, $prompt, $text, $attempt['provider'].'/'.$attempt['model']);
                if ($text === '' || AssistantSparePartNote::looksLikeOcrRefusal($text))
                {
                    continue;
                }

                return [
                    'text' => $text,
                    'usage' => $this->usageFromResponse($response, $attempt['model']),
                ];
            } catch (\Throwable $e)
            {
                $lastError = $e;
                Log::warning('AI OCR extraction failed', [
                    'error' => $e->getMessage(),
                    'path' => $absolutePath,
                    'model' => $attempt['model'],
                    'provider' => $attempt['provider'],
                    'attempt' => $index + 1,
                ]);
            }
        }

        if ($lastError !== null)
        {
            Log::warning('AI OCR extraction exhausted fallbacks', [
                'error' => $lastError->getMessage(),
                'path' => $absolutePath,
            ]);
        }

        return ['text' => null, 'usage' => null];
    }

    public function resolveOcrModel(): string
    {
        $configured = trim((string) config('ai.ocr_model', 'openai/gpt-4o-mini'));
        if ($configured !== '' && strtolower($configured) !== 'cheapest')
        {
            return $configured;
        }

        $provider = AiTasks::provider('ocr');
        $primary = is_array($provider) ? (string) ($provider[0] ?? 'openai') : $provider;

        try
        {
            $cheapest = app(AiManager::class)->textProvider($primary)->cheapestTextModel();
            if (is_string($cheapest) && trim($cheapest) !== '')
            {
                return trim($cheapest);
            }
        } catch (\Throwable)
        {
        }

        return 'openai/gpt-4o-mini';
    }

    public function resolveOcrFailoverModel(): string
    {
        return trim((string) config('ai.ocr_failover_model', 'anthropic/claude-haiku-4-5-20251001'));
    }

    /**
     * Config keeps provider/model (openai/gpt-4o-mini). The API wants them apart:
     * provider openai, model gpt-4o-mini.
     *
     * @return array{provider: string, model: string}
     */
    public function providerAndModel(string $configured): array
    {
        $configured = trim($configured);
        if (str_contains($configured, '/'))
        {
            [$provider, $model] = explode('/', $configured, 2);

            return [
                'provider' => strtolower($provider),
                'model' => $model,
            ];
        }

        $provider = AiTasks::provider('ocr');

        return [
            'provider' => is_array($provider) ? (string) ($provider[0] ?? 'openai') : $provider,
            'model' => $configured,
        ];
    }

    /**
     * @return array{model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int}|null
     */
    private function usageFromResponse(mixed $response, string $model): ?array
    {
        $usage = $response->usage ?? null;
        $prompt = is_array($usage)
            ? (int) ($usage['prompt_tokens'] ?? $usage['promptTokens'] ?? 0)
            : (int) ($usage->promptTokens ?? $usage->prompt_tokens ?? 0);
        $completion = is_array($usage)
            ? (int) ($usage['completion_tokens'] ?? $usage['completionTokens'] ?? 0)
            : (int) ($usage->completionTokens ?? $usage->completion_tokens ?? 0);
        $total = $prompt + $completion;
        if ($total <= 0)
        {
            return null;
        }

        return [
            'model' => $model,
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total,
        ];
    }

    private function uploadedFileFromPath(string $absolutePath, ?string $originalName = null): UploadedFile
    {
        $detectedMime = mime_content_type($absolutePath) ?: 'application/octet-stream';
        $name = is_string($originalName) && trim($originalName) !== ''
            ? basename($originalName)
            : basename($absolutePath);
        $mime = $this->mimeFromName($name, $detectedMime);

        if (pathinfo($name, PATHINFO_EXTENSION) === '')
        {
            $extension = match (true)
            {
                str_contains($mime, 'pdf') => 'pdf',
                str_contains($mime, 'jpeg'), str_contains($mime, 'jpg') => 'jpg',
                str_contains($mime, 'png') => 'png',
                str_contains($mime, 'webp') => 'webp',
                default => '',
            };

            if ($extension !== '')
            {
                $name .= '.'.$extension;
                $mime = $this->mimeFromName($name, $mime);
            }
        }

        return new UploadedFile($absolutePath, $name, $mime, null, true);
    }

    private function mimeFromName(string $name, string $fallback): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION)))
        {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => $fallback !== '' ? $fallback : 'application/octet-stream',
        };
    }

    private function logTokenUsage(mixed $response, ?int $teamId, string $input, string $output, string $model): void
    {
        if ($teamId === null)
        {
            return;
        }

        $promptTokens = (int) (($response->usage->promptTokens ?? 0) ?: 0);
        $completionTokens = (int) (($response->usage->completionTokens ?? 0) ?: 0);
        $totalTokens = $promptTokens + $completionTokens;
        if ($totalTokens <= 0)
        {
            return;
        }

        try
        {
            $ocrModuleId = Module::query()->where('key', 'ocr')->value('id');

            TokenUsageLog::withoutGlobalScopes()->create([
                'team_id' => $teamId,
                'module_id' => $ocrModuleId ?? TokenUsageLog::inferModuleId(),
                'service' => 'DocumentAiOcrService',
                'json_size' => strlen($input),
                'toon_size' => strlen($output),
                'json_tokens' => $totalTokens,
                'toon_tokens' => 0,
                'savings_percentage' => 0,
                'used_toon' => false,
                'billed_usage' => BilledUsage::capture($teamId, $promptTokens, $completionTokens, 0, $model),
            ]);
        } catch (\Throwable $e)
        {
            Log::warning('AI OCR token usage log failed', [
                'error' => $e->getMessage(),
                'team_id' => $teamId,
            ]);
        }
    }
}
