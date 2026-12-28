<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MessageVersion extends Model
{
    /** @use HasFactory<\Database\Factories\MessageVersionFactory> */
    use HasFactory;

    protected $fillable = [
        'team_id',
        'message_id',
        'version',
        'subject',
        'mail_html',
        'metadata',
        'creator_id',
    ];

    protected $casts = [
        'version' => 'integer',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder): void
        {
            if (auth()->check())
            {
                $builder->where('message_versions.team_id', auth()->user()->currentTeam->id);
            }
        });
    }

    /**
     * Only serialize version creation. Most deliveries can reuse the latest
     * snapshot without locking the campaign while other workers send it.
     */
    public static function forSending(Message $message): self
    {
        $html = $message->resolveMailHtml();
        $metadata = $message->metadata;
        if (trim($html) === '')
        {
            $metadata['fallback_text'] = $message->text;
        }

        $latest = $message->versions()->first();
        if ($latest?->matchesContent($message->name, $html, $metadata))
        {
            return $latest;
        }

        return $message->getConnection()->transaction(function () use ($message, $html, $metadata): self
        {
            Message::query()->where('team_id', $message->team_id)->lockForUpdate()->findOrFail($message->id, ['id']);
            $latest = $message->versions()->first();
            if ($latest?->matchesContent($message->name, $html, $metadata))
            {
                return $latest;
            }

            return $message->versions()->create([
                'team_id' => $message->team_id,
                'version' => ($latest?->version ?? 0) + 1,
                'subject' => $message->name,
                'mail_html' => $html,
                'metadata' => $metadata,
            ]);
        });
    }

    private function matchesContent(string $subject, string $html, array $metadata): bool
    {
        $stored = $this->metadata;
        if ($this->subject !== $subject || $this->mail_html !== $html || ! is_array($stored['subjects'] ?? null))
        {
            return false;
        }

        ksort($stored['subjects']);
        ksort($metadata['subjects']);
        ksort($stored);
        ksort($metadata);

        return $stored === $metadata;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MessageDelivery::class);
    }
}
