<?php

namespace App\Support;

final class MessageSubjectRotation
{
    /** @return array<string, string> */
    public static function subjects(mixed $metadata, string $primary): array
    {
        return is_array($metadata) && ($metadata['subject_rotation'] ?? null) === true
            ? self::validatedMap($metadata, $primary)
            : [];
    }

    /** @return array<string, string> */
    public static function validatedMap(mixed $metadata, string $primary): array
    {
        $subjects = is_array($metadata) ? ($metadata['subjects'] ?? null) : null;
        if (! is_array($subjects) || count($subjects) < 2 || count($subjects) > 5 || ($subjects['A'] ?? null) !== $primary)
        {
            return [];
        }

        $ordered = [];
        $seen = [];
        foreach (array_slice(['A', 'B', 'C', 'D', 'E'], 0, count($subjects)) as $key)
        {
            $subject = $subjects[$key] ?? null;
            if (! is_string($subject) || mb_strlen(trim($subject)) < 3 || mb_strlen($subject) > 50
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}<>]/u', $subject) !== 0)
            {
                return [];
            }

            $normalized = mb_strtolower(trim($subject));
            if (isset($seen[$normalized]))
            {
                return [];
            }

            $seen[$normalized] = true;
            $ordered[$key] = $subject;
        }

        return $ordered;
    }
}
