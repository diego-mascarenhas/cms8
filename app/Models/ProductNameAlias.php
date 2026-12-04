<?php

namespace App\Models;

use App\Support\SearchNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductNameAlias extends Model
{
    protected $fillable = [
        'team_id',
        'product_id',
        'source',
        'normalized',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check() && auth()->user()->currentTeam)
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('team');
    }

    public static function remember(int $teamId, string $source, Product $product): self
    {
        $source = trim($source);

        return static::withoutGlobalScope('team')->updateOrCreate(
            [
                'team_id' => $teamId,
                'normalized' => mb_substr(SearchNormalizer::normalize($source), 0, 255),
            ],
            [
                'source' => mb_substr($source, 0, 255),
                'product_id' => $product->id,
            ],
        );
    }

    public static function forget(int $teamId, string $source): void
    {
        $normalized = mb_substr(SearchNormalizer::normalize($source), 0, 255);
        if ($normalized === '')
        {
            return;
        }

        static::withoutGlobalScope('team')
            ->where('team_id', $teamId)
            ->where('normalized', $normalized)
            ->delete();
    }

    public static function productFor(int $teamId, string $source): ?Product
    {
        $normalized = mb_substr(SearchNormalizer::normalize($source), 0, 255);
        if ($normalized === '')
        {
            return null;
        }

        $alias = static::withoutGlobalScope('team')
            ->where('team_id', $teamId)
            ->where('normalized', $normalized)
            ->first();
        if ($alias === null)
        {
            return null;
        }

        return Product::withoutGlobalScope('team')
            ->where('team_id', $teamId)
            ->whereKey($alias->product_id)
            ->first();
    }
}
