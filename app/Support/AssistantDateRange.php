<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Shared Y-m-d range parsing for assistant list/search tools.
 */
class AssistantDateRange
{
    /**
     * Tool input_schema properties for created_at filters.
     *
     * @return array<string, array{type: string, description: string}>
     */
    public static function createdSchemaProperties(string $entityLabel = 'records'): array
    {
        return [
            'created_from' => [
                'type' => 'string',
                'description' => 'Inclusive start of creation date (created_at) as Y-m-d. Use with FECHA DE HOY for «ayer», «esta semana», «altas de '.$entityLabel.'».',
            ],
            'created_to' => [
                'type' => 'string',
                'description' => 'Inclusive end of creation date (created_at) as Y-m-d. For a single day set created_from and created_to to that day.',
            ],
        ];
    }

    /**
     * Tool input_schema properties for a business date column (e.g. invoices.date).
     *
     * @return array<string, array{type: string, description: string}>
     */
    public static function columnSchemaProperties(string $fromKey, string $toKey, string $columnLabel): array
    {
        return [
            $fromKey => [
                'type' => 'string',
                'description' => 'Inclusive start of '.$columnLabel.' as Y-m-d (relative to FECHA DE HOY when the user says hoy/ayer/esta semana).',
            ],
            $toKey => [
                'type' => 'string',
                'description' => 'Inclusive end of '.$columnLabel.' as Y-m-d. For a single day set both bounds to that day.',
            ],
        ];
    }

    public static function parse(?string $value): ?string
    {
        if ($value === null)
        {
            return null;
        }

        $raw = trim($value);
        if ($raw === '')
        {
            return null;
        }

        try
        {
            return Carbon::parse($raw)->toDateString();
        } catch (\Throwable)
        {
            return null;
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    public static function normalize(?string $from, ?string $to): array
    {
        $from = self::parse($from);
        $to = self::parse($to);

        if ($from !== null && $to !== null && $from > $to)
        {
            return [$to, $from];
        }

        return [$from, $to];
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public static function applyCreatedAt(Builder $query, ?string $from, ?string $to, string $column = 'created_at'): void
    {
        [$from, $to] = self::normalize($from, $to);

        if ($from !== null)
        {
            $query->whereDate($column, '>=', $from);
        }
        if ($to !== null)
        {
            $query->whereDate($column, '<=', $to);
        }
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public static function applyDateColumn(Builder $query, string $column, ?string $from, ?string $to): void
    {
        self::applyCreatedAt($query, $from, $to, $column);
    }

    public static function hasBounds(?string $from, ?string $to): bool
    {
        return self::parse($from) !== null || self::parse($to) !== null;
    }

    public static function label(?string $from, ?string $to, string $prefix = 'created'): string
    {
        [$from, $to] = self::normalize($from, $to);

        if ($from === null && $to === null)
        {
            return '';
        }

        if ($from !== null && $to !== null)
        {
            if ($from === $to)
            {
                return ' '.$prefix.' on '.$from;
            }

            return ' '.$prefix.' '.$from.'..'.$to;
        }

        if ($from !== null)
        {
            return ' '.$prefix.' on/after '.$from;
        }

        return ' '.$prefix.' on/before '.$to;
    }
}
