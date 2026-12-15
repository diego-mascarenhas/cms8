<?php

namespace App\Http\Requests\Api;

use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Support\AssignableTeamUsers;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use stdClass;

class MeetingReportRequest extends FormRequest
{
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
        foreach (['team_id', 'user_id', 'confirmed', 'page'] as $key)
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

        return $scope + match ($this->route()->getActionMethod())
        {
            'store' => [
                'title' => ['required', 'string', 'max:255', 'not_regex:/\x00/'],
                'kind' => ['required', 'string', 'in:simulation,live'],
                'journal' => ['bail', 'required', 'string', $this->validateJournal(...)],
                'audio' => ['bail', 'sometimes', 'prohibited_if:kind,live', 'file', 'max:65536', 'mimetypes:audio/wav,audio/x-wav,audio/wave,audio/vnd.wave,audio/webm,video/webm'],
                'video' => ['bail', 'sometimes', 'prohibited_if:kind,live', 'file', 'max:65536', 'mimetypes:video/mp4,video/webm'],
            ],
            'share' => [
                'share_media' => ['required', 'boolean:strict'],
                'allow_comments' => ['required', 'boolean:strict'],
                'password' => ['nullable', 'string', 'min:8', 'regex:/\A[^\x00]{8,72}\z/'],
                'expires_at' => [...$date, 'after:now'],
            ],
            'contribute' => [
                'channel' => ['required', 'string', 'in:email,whatsapp,phone,other,chat'],
                'author' => ['nullable', 'string', 'max:255', 'not_regex:/\x00/'],
                'text' => ['required', 'string', 'max:2000', 'not_regex:/\x00/'],
                'occurred_at' => $date,
            ],
            'revoke' => [],
        };
    }

    protected function passedValidation(): void
    {
        abort_unless($this->validated('team_id') === (int) $this->user()->current_team_id
            && $this->validated('user_id') === (int) $this->user()->id, 409);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.in' => 'Confirmá la operación.',
            'audio.prohibited_if' => 'El acta del chat público no admite grabaciones.',
            'video.prohibited_if' => 'El acta del chat público no admite grabaciones.',
            'audio.mimetypes' => 'Enviá audio WAV o WebM.',
            'video.mimetypes' => 'Enviá vídeo MP4 o WebM.',
            'expires_at.after' => 'La fecha de vencimiento debe ser futura.',
            'password.regex' => 'La contraseña debe tener entre 8 caracteres y 72 bytes.',
        ];
    }

    /** Keep JSON lists distinct from objects and validate large recordings in one pass. */
    private function validateJournal(string $attribute, string $value, Closure $fail): void
    {
        $journal = strlen($value) <= 1048576 ? json_decode($value, false, 12) : null;
        if (! $this->hasOnly($journal, ['started', 'duration', 'speakers', 'turns', 'snapshots', 'warnings', 'chat'])
            || validator(['started' => $journal->started ?? null], ['started' => ['bail', 'required', 'string', self::ISO_DATE, 'date']])->fails()
            || ! $this->seconds($journal->duration ?? null, 86400)
            || ! $this->entries($journal->speakers ?? null, 200)
            || ! $this->entries($journal->turns ?? null, 10000)
            || ! $this->entries($journal->snapshots ?? null, 1000)
            || ! $this->entries($journal->warnings ?? null, 200)
            || ! $this->entries($journal->chat ?? null, 5000))
        {
            $fail('El informe no es válido o supera el límite de 1 MiB.');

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
            if (! $this->hasOnly($snapshot, ['summary', 'topic', 'items', 'received', 'final'])
                || ! $this->label($snapshot->summary ?? null, 16000, true)
                || ! $this->label($snapshot->topic ?? null, 2000, true)
                || ! $this->seconds($snapshot->received ?? null, 172800)
                || ! is_bool($snapshot->final ?? null)
                || ! $this->entries($snapshot->items ?? null, 100))
            {
                $fail('Análisis no válido.');

                return;
            }
            foreach ($snapshot->items as $item)
            {
                if (! $this->hasOnly($item, ['kind', 'at', 'text', 'owner'])
                    || ! in_array($item->kind ?? null, self::INSIGHTS, true)
                    || ! $this->label($item->text ?? null, 4000)
                    || ! $this->seconds($item->at ?? null, $journal->duration)
                    || (property_exists($item, 'owner') && ! $this->label($item->owner)))
                {
                    $fail('Elemento de análisis no válido.');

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
        return is_string($value) && ($allowEmpty || trim($value) !== '') && mb_strlen($value) <= $max;
    }

    private function seconds(mixed $value, float $limit): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= $limit;
    }
}
