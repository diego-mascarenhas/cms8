<?php

namespace App\Http\Requests\Api;

use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Support\AssignableTeamUsers;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use stdClass;

class MeetingReportRequest extends FormRequest
{
    public const MAX_JOURNAL_BYTES = 1048576;

    public const MAX_SNAPSHOTS = 1000;

    private const ISO_DATE = 'regex:/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D';

    private const INSIGHTS = ['decision', 'task', 'question', 'agreement', 'disagreement', 'tone', 'topic'];

    public function authorize(): bool
    {
        $user = $this->user();

        return $user->current_team_id && $user->currentTeam
            && AssignableTeamUsers::includes($user, $user->currentTeam)
            && EnsureGrowhitWorkspace::activeTeam($user)->hasModule('meetings');
    }

    public function validationData(): array
    {
        $data = $this->isMethod('POST') ? $this->request->all() + $this->allFiles() : $this->query->all();
        if ($this->routeIs('api.growhit-game.meeting-reports.synthesize') && ($data['confirmed'] ?? null) === true)
        {
            $data['confirmed'] = 1;
        }
        foreach (['team_id', 'user_id', 'confirmed', 'page', 'recording_id', 'offset'] as $key)
        {
            if (is_string($data[$key] ?? null) && ctype_digit($data[$key]) && filter_var($data[$key], FILTER_VALIDATE_INT) !== false)
            {
                $data[$key] = (int) $data[$key];
            }
        }

        return $data;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $scope = [
            'team_id' => ['required', 'integer:strict', 'min:1'],
            'user_id' => ['required', 'integer:strict', 'min:1'],
        ];
        if (! $this->isMethod('POST'))
        {
            return $scope + ['page' => ['sometimes', 'integer:strict', 'between:1,1000000']];
        }

        $scope['confirmed'] = ['required', 'integer:strict', 'in:1'];
        $date = ['bail', 'nullable', 'string', self::ISO_DATE, 'date'];
        $attaching = $this->request->has('recording_id');
        $recording = ['bail', 'sometimes', $attaching || $this->missingRecordingConsent() ? 'prohibited' : 'file', 'max:65536'];
        $consent = ['required', 'string', 'in:1'];

        return $scope + match ($this->route()->getActionMethod())
        {
            'startRecording' => [
                'recording_consent' => $consent,
                'video' => ['required', 'boolean:strict'],
            ],
            'recordingChunk' => [
                'recording_consent' => $consent,
                'type' => ['required', 'string', 'in:audio,video'],
                'extension' => ['required', 'string', 'in:webm,mp4,ogg'],
                'offset' => ['required', 'integer:strict', 'between:0,536870912'],
                'chunk' => ['bail', 'required', 'file', 'max:768'],
            ],
            'store' => [
                'title' => ['required', 'string', 'max:255', 'not_regex:/\x00/'],
                'kind' => ['required', 'string', $attaching ? 'in:live' : 'in:simulation,live'],
                'journal' => ['bail', 'required', 'string', $this->validateJournal(...)],
                'room' => ['sometimes', 'required', 'prohibited_unless:kind,live', 'uuid'],
                'discussion' => ['sometimes', 'required', 'prohibited_unless:kind,live', 'string'],
                'recording_consent' => $attaching ? $consent : ['sometimes', ...$consent],
                'recording_id' => ['sometimes', 'integer:strict', 'min:1'],
                'audio' => [...$recording, 'mimetypes:audio/wav,audio/x-wav,audio/wave,audio/vnd.wave,audio/webm,video/webm,audio/mp4,video/mp4,audio/ogg'],
                'video' => [...$recording, 'mimetypes:video/mp4,video/webm'],
            ],
            'share' => [
                'share_media' => ['required', 'boolean:strict'],
                'allow_comments' => ['required', 'boolean:strict'],
                'allow_votes' => ['sometimes', 'boolean:strict'],
                'password' => ['nullable', 'string', 'min:8', 'regex:/\A[^\x00]{8,72}\z/'],
                'expires_at' => [...$date, 'after:now'],
            ],
            'contribute' => [
                'channel' => ['required', 'string', 'in:email,whatsapp,phone,other,chat'],
                'target' => ['sometimes', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
                'author' => ['nullable', 'string', 'max:255', 'not_regex:/\x00/'],
                'text' => ['required', 'string', 'max:2000', 'not_regex:/\x00/'],
                'occurred_at' => $date,
            ],
            'revoke', 'synthesize' => [],
        };
    }

    private function missingRecordingConsent(): bool
    {
        $body = $this->request->all();

        return ($body['kind'] ?? null) === 'live' && ($body['recording_consent'] ?? null) !== '1';
    }

    protected function passedValidation(): void
    {
        abort_unless($this->validated('team_id') === (int) $this->user()->current_team_id
            && $this->validated('user_id') === (int) $this->user()->id, 409);

        if ($this->validated('discussion') !== null)
        {
            $this->validateDiscussion($this->validated('discussion'));
        }
    }

    private function validateDiscussion(string $value): void
    {
        $entries = strlen($value) <= 262144 ? json_decode($value, false, 4) : null;
        if (! $this->entries($entries, 240))
        {
            throw ValidationException::withMessages(['discussion' => 'El análisis por persona no es válido o es demasiado extenso.']);
        }

        $journal = json_decode($this->validated('journal'), true, 12, JSON_THROW_ON_ERROR);
        $sources = [];
        foreach ([$journal['turns'], $journal['chat']] as $events)
        {
            foreach ($events as $event)
            {
                $sources[$event['speaker'] ?? $event['author']][(string) ($event['start'] ?? $event['at'])][] = $event['text'] ?? '';
            }
        }
        foreach ($entries as $entry)
        {
            if (! $this->hasOnly($entry, ['speaker', 'at', 'quote', 'kind', 'topic', 'point'])
                || ! $this->label($entry->speaker ?? null)
                || ! $this->seconds($entry->at ?? null, $journal['duration'])
                || ! $this->label($entry->quote ?? null, 500)
                || ! $this->label($entry->topic ?? null, 200)
                || (property_exists($entry, 'point') && ! $this->label($entry->point, 200))
                || ! in_array($entry->kind ?? null, ['opinion', 'agreement', 'disagreement', 'state', 'intent'], true)
                || ! array_any($sources[$entry->speaker][(string) $entry->at] ?? [], fn (string $text): bool => str_contains($text, $entry->quote)))
            {
                throw ValidationException::withMessages(['discussion' => 'Cada opinión debe citar una intervención o mensaje de esa persona en el momento indicado.']);
            }
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.in' => 'Confirmá la operación.',
            'room.uuid' => 'El identificador de la sala no es válido.',
            'recording_consent.required' => 'Confirmá el permiso para guardar la grabación en el historial privado.',
            'recording_consent.in' => 'Confirmá el consentimiento para guardar la grabación.',
            'chunk.max' => 'El fragmento de grabación supera 768 KiB.',
            'offset.between' => 'Posición de grabación no válida.',
            'audio.prohibited' => 'Se requiere consentimiento para guardar el audio.',
            'video.prohibited' => 'Se requiere consentimiento para guardar el vídeo.',
            'audio.mimetypes' => 'Enviá audio WAV, WebM, MP4 u OGG.',
            'video.mimetypes' => 'Enviá vídeo MP4 o WebM.',
            'expires_at.after' => 'La fecha de vencimiento debe ser futura.',
            'password.regex' => 'La contraseña debe tener entre 8 caracteres y 72 bytes.',
        ];
    }

    /** Keep JSON lists distinct from objects and validate large recordings in one pass. */
    private function validateJournal(string $attribute, string $value, Closure $fail): void
    {
        $journal = strlen($value) <= self::MAX_JOURNAL_BYTES ? json_decode($value, false, 12) : null;
        if (! $this->hasOnly($journal, ['started', 'duration', 'speakers', 'turns', 'snapshots', 'warnings', 'chat'])
            || validator(['started' => $journal->started ?? null], ['started' => ['bail', 'required', 'string', self::ISO_DATE, 'date']])->fails()
            || ! $this->seconds($journal->duration ?? null, 86400)
            || ! $this->entries($journal->speakers ?? null, 200)
            || ! $this->entries($journal->turns ?? null, 10000)
            || ! $this->entries($journal->snapshots ?? null, self::MAX_SNAPSHOTS)
            || ! $this->entries($journal->warnings ?? null, 200)
            || ! $this->entries($journal->chat ?? null, 5000))
        {
            $fail('El informe no es válido o supera el límite de 1 MiB.');

            return;
        }

        if ($journal->turns && $this->missingRecordingConsent())
        {
            $fail('recording_consent', 'Se requiere consentimiento para guardar las intervenciones de voz.');

            return;
        }

        foreach ($journal->speakers as $speaker)
        {
            if (! $this->hasOnly($speaker, ['name', 'role'])
                || ! $this->label($speaker->name ?? null) || ! $this->label($speaker->role ?? null, 255, true))
            {
                $fail('Participante no válido.');

                return;
            }
        }

        foreach ($journal->turns as $turn)
        {
            if (! $this->hasOnly($turn, ['speaker', 'start', 'end', 'text', 'received'])
                || ! $this->label($turn->speaker ?? null)
                || ! $this->seconds($turn->end ?? null, $journal->duration)
                || ! $this->seconds($turn->start ?? null, $turn->end)
                || (property_exists($turn, 'text') && ! $this->label($turn->text, 4000, true))
                || (property_exists($turn, 'received') && ! $this->seconds($turn->received, 172800)))
            {
                $fail('Intervención no válida.');

                return;
            }
        }

        foreach ($journal->snapshots as $snapshot)
        {
            if (! $this->hasOnly($snapshot, ['summary', 'topic', 'items', 'topics', 'received', 'final'])
                || ! $this->label($snapshot->summary ?? null, 16000, true)
                || ! $this->label($snapshot->topic ?? null, 2000, true)
                || ! $this->seconds($snapshot->received ?? null, 172800)
                || ! is_bool($snapshot->final ?? null)
                || ! $this->validInsights($snapshot->items ?? null, $journal->duration)
                || (property_exists($snapshot, 'topics') && ! $this->entries($snapshot->topics, 24)))
            {
                $fail('Análisis no válido.');

                return;
            }
            foreach ($snapshot->topics ?? [] as $topic)
            {
                if (! $this->hasOnly($topic, ['title', 'conclusion', 'items'])
                    || ! $this->label($topic->title ?? null, 255)
                    || ! $this->label($topic->conclusion ?? null, 4000)
                    || ! $this->validInsights($topic->items ?? null, $journal->duration))
                {
                    $fail('Tema de análisis no válido.');

                    return;
                }
            }
        }

        foreach ($journal->warnings as $warning)
        {
            if (! $this->label($warning, 2000, true))
            {
                $fail('Aviso no válido.');

                return;
            }
        }

        foreach ($journal->chat as $message)
        {
            if (! $this->hasOnly($message, ['author', 'text', 'at'])
                || ! $this->label($message->author ?? null)
                || ! $this->label($message->text ?? null, 2000)
                || ! $this->seconds($message->at ?? null, $journal->duration))
            {
                $fail('Mensaje de chat no válido.');

                return;
            }
        }
    }

    private function validInsights(mixed $items, float $duration): bool
    {
        if (! $this->entries($items, 100))
        {
            return false;
        }
        foreach ($items as $item)
        {
            if (! $this->hasOnly($item, ['kind', 'at', 'text', 'owner'])
                || ! in_array($item->kind ?? null, self::INSIGHTS, true)
                || ! $this->label($item->text ?? null, 4000)
                || ! $this->seconds($item->at ?? null, $duration)
                || (property_exists($item, 'owner') && ! $this->label($item->owner)))
            {
                return false;
            }
        }

        return true;
    }

    private function hasOnly(mixed $value, array $keys): bool
    {
        return $value instanceof stdClass && ! array_diff(array_keys((array) $value), $keys);
    }

    private function entries(mixed $value, int $limit): bool
    {
        return is_array($value) && count($value) <= $limit;
    }

    private function label(mixed $value, int $max = 255, bool $allowEmpty = false): bool
    {
        return is_string($value) && ! str_contains($value, "\0") && ($allowEmpty || trim($value) !== '') && mb_strlen($value) <= $max;
    }

    private function seconds(mixed $value, float $limit): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= $limit;
    }
}
