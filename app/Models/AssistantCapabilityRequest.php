<?php

namespace App\Models;

use App\Enums\AssistantCapabilityRequestCategory;
use App\Enums\AssistantCapabilityRequestSource;
use App\Enums\AssistantCapabilityRequestStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class AssistantCapabilityRequest extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'team_id',
        'user_id',
        'user_message',
        'message_hash',
        'assistant_reply_excerpt',
        'source',
        'category',
        'status',
        'notes',
        'external_url',
        'occurrence_count',
    ];

    protected $casts = [
        'source' => AssistantCapabilityRequestSource::class,
        'category' => AssistantCapabilityRequestCategory::class,
        'status' => AssistantCapabilityRequestStatus::class,
        'occurrence_count' => 'integer',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashMessage(string $message): string
    {
        $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $message) ?? $message));

        return hash('sha256', $normalized);
    }

    public function touchOccurrence(?string $replyExcerpt = null): void
    {
        $this->occurrence_count = (int) $this->occurrence_count + 1;
        if ($replyExcerpt !== null && $replyExcerpt !== '')
        {
            $this->assistant_reply_excerpt = Str::limit($replyExcerpt, 1000, '');
        }
        $this->save();
    }
}
