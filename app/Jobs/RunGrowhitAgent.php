<?php

namespace App\Jobs;

use App\Models\TeamSnapshot;
use App\Services\TokenUsageLogService;
use App\Support\AiTasks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

use function Laravel\Ai\agent;

class RunGrowhitAgent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $teamId, public int $runId, public int $version) {}

    public function handle(): void
    {
        $data = $this->transition('queued', 'working');
        if (! $data)
        {
            return;
        }
        $ask = $data['peerId'] !== null && ! isset($data['answer']);
        $instructions = 'You are a department specialist in Growhit. Respond in Spanish, in plain text. '
            .'Use only the supplied brief and clarification. You have no external tools, messaging, publishing or access to company records. '
            .'Do not claim actions or invent business facts. '
            .($ask ? 'Ask the department colleague ONE short, specific question to improve this deliverable. Output only the question.'
                : 'Prepare the requested deliverable for human review, not just a promise to do it. State necessary assumptions. Use at most 600 words.');
        $prompt = json_encode(array_intersect_key($data, array_flip(['department', 'brief', 'question', 'answer'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        try
        {
            $response = agent(instructions: $instructions, messages: [], tools: [])
                ->prompt($prompt, [], AiTasks::provider('assistant'), AiTasks::model('assistant'), 45);
            $text = trim((string) $response->text);
            TokenUsageLogService::logFromAiResponse(
                teamId: $this->teamId,
                service: 'RunGrowhitAgent',
                usage: $response->usage,
                moduleKey: 'assistant',
                inputSize: strlen($prompt),
                outputSize: strlen($text),
                model: AiTasks::model('assistant'),
            );
            if ($text === '')
            {
                throw new RuntimeException('Empty department agent response.');
            }
            $this->transition('working', $ask ? 'waiting' : 'done', [
                ($ask ? 'question' : 'result') => Str::limit($text, $ask ? 800 : 8000),
            ]);
        } catch (Throwable $error)
        {
            $this->failed($error);
            report($error);
        }
    }

    public function failed(?Throwable $error): void
    {
        $this->transition('working', 'failed');
    }

    /** @param array<string, string> $fields */
    private function transition(string $from, string $to, array $fields = []): ?array
    {
        $runs = TeamSnapshot::query()->forTeam($this->teamId)->ofType(TeamSnapshot::TYPE_GROWHIT_AGENT);

        return $runs->getConnection()->transaction(function () use ($runs, $from, $to, $fields): ?array
        {
            $row = $runs->lockForUpdate()->find($this->runId);
            $data = $row?->payload;
            if (! $data || $data['version'] !== $this->version || $data['state'] !== $from)
            {
                return null;
            }
            $data['state'] = $to;
            $data += $fields;
            $row->update(['payload' => $data, 'captured_at' => now()]);

            return $data;
        });
    }
}
