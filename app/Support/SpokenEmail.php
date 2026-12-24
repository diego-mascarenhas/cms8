<?php

namespace App\Support;

class SpokenEmail
{
    public static function normalize(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        if ($value === '')
        {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL))
        {
            return $value;
        }

        if (! str_contains($value, '@'))
        {
            $value = preg_replace('/\b(?:arroba|at)\b/u', '@', $value) ?? $value;
        }

        $value = preg_replace('/\b(?:punto|dot)\b/u', '.', $value) ?? $value;
        $value = preg_replace('/\b(?:guion bajo|guión bajo|underscore)\b/u', '_', $value) ?? $value;
        $value = preg_replace('/\b(?:guion|guión|dash)\b/u', '-', $value) ?? $value;
        $value = preg_replace('/\s+/u', '', $value) ?? $value;
        $value = str_replace([',', ';'], '.', $value);
        $value = trim($value, '.');

        return $value !== '' ? $value : null;
    }
}
