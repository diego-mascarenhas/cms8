<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KnowledgeChunk extends Model
{
    /** @use HasFactory<\Database\Factories\KnowledgeChunkFactory> */
    use HasFactory;

    protected $fillable = [
        'team_id',
        'knowledge_source_id',
        'knowledge_document_id',
        'position',
        'content',
        'embedding',
        'token_count',
    ];

    public function source(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class, 'knowledge_source_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(KnowledgeDocument::class, 'knowledge_document_id');
    }

    /**
     * @return list<float>
     */
    public function embeddingVector(): array
    {
        $raw = $this->embedding;
        if (is_array($raw))
        {
            return array_map('floatval', $raw);
        }

        if (! is_string($raw) || trim($raw) === '')
        {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded))
        {
            return array_map('floatval', $decoded);
        }

        $trimmed = trim($raw, "[] \t\n\r");
        if ($trimmed === '')
        {
            return [];
        }

        return array_map('floatval', explode(',', $trimmed));
    }
}
