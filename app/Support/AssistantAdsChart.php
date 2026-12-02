<?php

namespace App\Support;

use Laravel\Ai\Responses\Data\ToolResult;

final class AssistantAdsChart
{
    public const PREFIX = 'humano_ads_chart:';

    /**
     * @param  array<string, mixed>  $chart
     */
    public static function line(array $chart): string
    {
        $encoded = json_encode($chart, JSON_UNESCAPED_UNICODE);

        return self::PREFIX.(is_string($encoded) ? $encoded : '{}');
    }

    /**
     * Keep the spoken reply and attach each ads chart once, as a fenced block the chat can draw.
     */
    public static function appendToReply(string $text, mixed $toolResults): string
    {
        $text = self::stripSentinels($text);

        foreach (self::chartsFromResults($toolResults) as $chart)
        {
            $encoded = json_encode($chart, JSON_UNESCAPED_UNICODE);
            if (! is_string($encoded) || $encoded === '' || str_contains($text, $encoded))
            {
                continue;
            }

            $text .= "\n\n```ads-chart\n".$encoded."\n```";
        }

        return trim($text);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function chartsFromResults(mixed $toolResults): array
    {
        if ($toolResults instanceof \Illuminate\Support\Collection)
        {
            $toolResults = $toolResults->all();
        }

        if (! is_array($toolResults))
        {
            return [];
        }

        $charts = [];
        foreach ($toolResults as $result)
        {
            $body = '';
            if ($result instanceof ToolResult)
            {
                $body = is_string($result->result) ? $result->result : '';
            } elseif (is_array($result))
            {
                $body = is_string($result['result'] ?? null) ? $result['result'] : '';
            }

            if ($body === '' || ! str_contains($body, self::PREFIX))
            {
                continue;
            }

            if (preg_match('/'.preg_quote(self::PREFIX, '/').'(\{.*\})/s', $body, $match) !== 1)
            {
                continue;
            }

            $decoded = json_decode($match[1], true);
            if (is_array($decoded))
            {
                $charts[] = $decoded;
            }
        }

        return $charts;
    }

    private static function stripSentinels(string $text): string
    {
        $stripped = preg_replace('/'.preg_quote(self::PREFIX, '/').'\{.*\}/s', '', $text);

        return trim(is_string($stripped) ? $stripped : $text);
    }
}
