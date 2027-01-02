<?php

namespace App\Services\Knowledge;

class KnowledgeChunker
{
    /**
     * Split plain text into overlapping character windows.
     *
     * @return list<string>
     */
    public function chunk(string $text, ?int $size = null, ?int $overlap = null): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '')
        {
            return [];
        }

        $size = max(200, $size ?? (int) config('knowledge.chunk_size', 1200));
        $overlap = max(0, min($size - 1, $overlap ?? (int) config('knowledge.chunk_overlap', 200)));
        $length = mb_strlen($text);

        if ($length <= $size)
        {
            return [$text];
        }

        $chunks = [];
        $offset = 0;

        while ($offset < $length)
        {
            $slice = mb_substr($text, $offset, $size);
            $chunks[] = $slice;
            if ($offset + $size >= $length)
            {
                break;
            }
            $offset += $size - $overlap;
        }

        return $chunks;
    }
}
