<?php

namespace App\Services;

use App\Enums\AssistantCapabilityRequestCategory;
use App\Enums\AssistantCapabilityRequestSource;
use App\Enums\AssistantCapabilityRequestStatus;
use App\Models\AssistantCapabilityRequest;
use Illuminate\Support\Str;

class AssistantCapabilityGapCaptureService
{
    /**
     * @var list<string>
     */
    private const REFUSAL_PATTERNS = [
        'no tengo herramienta',
        'no tengo una herramienta',
        'no tengo una tool',
        'no tengo tool',
        "i don't have a tool",
        'i do not have a tool',
        "don't have a tool",
        'tendría que revisar uno por uno',
        'tendria que revisar uno por uno',
        'uno por uno',
        'unknown tool',
        'no puedo agrupar',
        'no puedo contar',
        'análisis externo',
        'analisis externo',
        'external analysis',
    ];

    public function captureFromAssistantReply(
        string $userMessage,
        string $assistantReply,
        ?int $teamId = null,
        ?int $userId = null,
    ): ?AssistantCapabilityRequest {
        $userMessage = trim($userMessage);
        $assistantReply = trim($assistantReply);

        if ($userMessage === '' || $assistantReply === '')
        {
            return null;
        }

        $source = $this->detectSource($assistantReply);
        if ($source === null)
        {
            return null;
        }

        return $this->upsert(
            userMessage: $userMessage,
            assistantReplyExcerpt: $assistantReply,
            source: $source,
            teamId: $teamId,
            userId: $userId,
            category: $this->guessCategory($userMessage),
        );
    }

    public function upsert(
        string $userMessage,
        ?string $assistantReplyExcerpt,
        AssistantCapabilityRequestSource $source,
        ?int $teamId = null,
        ?int $userId = null,
        ?AssistantCapabilityRequestCategory $category = null,
        ?string $notes = null,
    ): AssistantCapabilityRequest {
        $hash = AssistantCapabilityRequest::hashMessage($userMessage);
        $existing = AssistantCapabilityRequest::query()
            ->where('team_id', $teamId)
            ->where('message_hash', $hash)
            ->first();

        if ($existing instanceof AssistantCapabilityRequest)
        {
            $existing->touchOccurrence($assistantReplyExcerpt);

            return $existing->fresh();
        }

        return AssistantCapabilityRequest::query()->create([
            'team_id' => $teamId,
            'user_id' => $userId,
            'user_message' => Str::limit($userMessage, 5000, ''),
            'message_hash' => $hash,
            'assistant_reply_excerpt' => $assistantReplyExcerpt !== null
                ? Str::limit($assistantReplyExcerpt, 1000, '')
                : null,
            'source' => $source,
            'category' => $category,
            'status' => AssistantCapabilityRequestStatus::New,
            'notes' => $notes,
            'occurrence_count' => 1,
        ]);
    }

    public function detectSource(string $assistantReply): ?AssistantCapabilityRequestSource
    {
        $haystack = mb_strtolower($assistantReply);

        if (str_contains($haystack, 'unknown tool'))
        {
            return AssistantCapabilityRequestSource::UnknownTool;
        }

        foreach (self::REFUSAL_PATTERNS as $pattern)
        {
            if (str_contains($haystack, mb_strtolower($pattern)))
            {
                return AssistantCapabilityRequestSource::AutoRefusal;
            }
        }

        return null;
    }

    public function guessCategory(string $userMessage): ?AssistantCapabilityRequestCategory
    {
        $haystack = mb_strtolower($userMessage);

        if (preg_match('/factura|invoice|cobr|pago|billing|presupuesto/u', $haystack))
        {
            return AssistantCapabilityRequestCategory::Billing;
        }

        if (preg_match('/lead|contacto|crm|cliente|prefijo|tel[eé]fono|pa[ií]s|geo/u', $haystack))
        {
            return AssistantCapabilityRequestCategory::Crm;
        }

        if (preg_match('/agrup|distrib|reporte|an[aá]lisis|estad|count|m[eé]tric/u', $haystack))
        {
            return AssistantCapabilityRequestCategory::Analytics;
        }

        return AssistantCapabilityRequestCategory::Other;
    }
}
