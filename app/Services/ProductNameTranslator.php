<?php

namespace App\Services;

use App\Support\AiTasks;
use App\Support\SearchNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

use function Laravel\Ai\agent;

class ProductNameTranslator
{
    /**
     * Shop corrections, source name to the catalog name they picked.
     *
     * @var array<string, string>
     */
    private array $examples = [];

    /**
     * @param  array<string, string>  $examples
     */
    public function setExamples(array $examples): void
    {
        $this->examples = $examples;
    }

    /**
     * Spanish catalog name for each source name. The key is the original text.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    public function spanishNames(array $names): array
    {
        $unique = [];
        foreach ($names as $name)
        {
            $name = trim($name);
            if ($name !== '')
            {
                $unique[$name] = $name;
            }
        }

        if ($unique === [])
        {
            return [];
        }

        if (app()->runningUnitTests())
        {
            return $unique;
        }

        $resolved = [];
        $pending = [];
        foreach ($unique as $name)
        {
            $cached = Cache::get($this->cacheKey($name));
            if (is_string($cached) && $cached !== '')
            {
                $resolved[$name] = $cached;

                continue;
            }

            $pending[] = $name;
        }

        if ($pending === [])
        {
            return $resolved;
        }

        $translated = $this->translate($pending);
        foreach ($pending as $name)
        {
            $spanish = trim((string) ($translated[$this->fold($name)] ?? ''));
            if ($spanish === '')
            {
                $resolved[$name] = $name;

                continue;
            }

            Cache::put($this->cacheKey($name), $spanish, now()->addDays(30));
            $resolved[$name] = $spanish;
        }

        return $resolved;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function translate(array $names): array
    {
        $payload = json_encode(array_values($names), JSON_UNESCAPED_UNICODE);
        $instructions = <<<'PROMPT'
You translate product names into the short Spanish name an Argentine butcher or grocery would use. No brand, no weight, no pack size.

Respond with ONLY a JSON object:
{"items":[{"source":"the original name exactly as given","name":"spanish name"}]}

Rules:
- One item per source name, in the same order.
- If the name is already Spanish, return it unchanged.
- Use the everyday cut name. Examples: PORK SHOULDER is paleta de cerdo, PORK BELLY is panceta, PORK LEG is pernil de cerdo, PORK SPARE RIBS is ribs de cerdo, BEEF RUMP is nalga, BEEF OX TAIL is rabo, BREAD CRUMBS is pan rallado.
- Do not invent a brand or a product that was not asked for.
PROMPT;

        $corrections = $this->exampleLines();
        if ($corrections !== '')
        {
            $instructions .= "\n\nThis shop already corrected these names. Prefer the same wording for similar products:\n".$corrections;
        }

        try
        {
            $response = AiTasks::prompt(
                agent(instructions: $instructions, messages: [], tools: []),
                $instructions."\n\nNames:\n".$payload,
                90,
                'shop',
            );
            $text = (string) ($response->text ?? '');
        } catch (\Throwable $exception)
        {
            Log::warning('Product name translation failed', ['error' => $exception->getMessage()]);

            return [];
        }

        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/', $text, $match) === 1)
        {
            $text = trim($match[1]);
        }

        $decoded = json_decode(trim($text), true);
        $items = is_array($decoded) ? ($decoded['items'] ?? null) : null;
        if (! is_array($items))
        {
            return [];
        }

        $mapped = [];
        foreach ($items as $item)
        {
            if (! is_array($item))
            {
                continue;
            }

            $source = $this->fold((string) ($item['source'] ?? ''));
            $spanish = trim((string) ($item['name'] ?? ''));
            if ($source !== '' && $spanish !== '')
            {
                $mapped[$source] = $spanish;
            }
        }

        return $mapped;
    }

    private function exampleLines(): string
    {
        $lines = [];
        foreach ($this->examples as $source => $name)
        {
            $source = trim((string) $source);
            $name = trim((string) $name);
            if ($source === '' || $name === '')
            {
                continue;
            }

            $lines[] = $source.' is '.$name;
            if (count($lines) >= 12)
            {
                break;
            }
        }

        return implode("\n", $lines);
    }

    private function cacheKey(string $name): string
    {
        return 'product-name-es:v1:'.md5($this->fold($name));
    }

    private function fold(string $name): string
    {
        return SearchNormalizer::normalize($name);
    }
}
