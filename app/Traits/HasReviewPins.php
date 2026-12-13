<?php

namespace App\Traits;

use App\Models\ReviewItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Schema;

trait HasReviewPins
{
    public function reviewItems(): MorphMany
    {
        return $this->morphMany(ReviewItem::class, 'reviewable');
    }

    public function scopeWithReviewPin(Builder $query, User $user): Builder
    {
        if (! $user->can('use-reviews') || ! Schema::hasTable('review_items'))
        {
            return $query;
        }

        return $query->withExists([
            'reviewItems as has_review_pin' => fn (Builder $reviews): Builder => $reviews->pinnedBy($user),
        ]);
    }
}
