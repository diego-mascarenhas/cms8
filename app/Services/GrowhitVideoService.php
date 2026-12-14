<?php

namespace App\Services;

use App\Enums\GrowhitDepartmentKey;
use App\Models\Team;
use App\Models\User;
use App\Services\PaidAds\GrokImagineVideoService;
use App\Services\PaidAds\PaidAdVideoGenerationService;
use App\Services\PaidAds\PaidAdVideoScriptService;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GrowhitVideoService
{
    public function requested(string $department, string $brief, GrowhitDepartmentKey|string|null $key = null): bool
    {
        $brief = Str::lower(Str::ascii($brief));
        $standard = $key instanceof GrowhitDepartmentKey ? $key : GrowhitDepartmentKey::tryFrom((string) $key);
        $isMarketing = $standard === GrowhitDepartmentKey::Marketing
            || preg_match('/\b(marketing|mercadotecnia|publicidad)\b/i', Str::ascii($department)) === 1;

        return $isMarketing
            && preg_match('/\b(videos?|reels?|spots?|videoclips?)\b/', $brief) === 1
            && preg_match('/\b(publicitari[oa]s?|promocional(?:es)?|publicidad|anuncios?|pauta|campana|reels?|spots?|ads?)\b/', $brief) === 1;
    }

    public function storyboard(int $teamId, array $run): array
    {
        $goal = $run['brief'];
        if (isset($run['answer']))
        {
            $goal .= "\nConsulta: ".$run['question']."\nRespuesta: ".$run['answer'];
        }
        if (isset($run['changes']))
        {
            $goal .= "\nStoryboard anterior: ".json_encode($run['storyboard'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                ."\nCambios solicitados: ".$run['changes'];
        }
        $board = app(PaidAdVideoScriptService::class)->suggest(Team::query()->findOrFail($teamId), ['goal' => $goal]);

        return [
            'stage' => 'review', 'storyboard' => $board, 'peerId' => $run['authorId'], 'peer' => $run['author'],
            'question' => null, 'answer' => null, 'shared' => false, 'feedback' => [],
        ];
    }

    public function isReview(array $run): bool
    {
        return ($run['stage'] ?? null) === 'review' && $run['state'] === 'waiting';
    }

    public function respond(array $run, User $user, bool $manager, string $text): array
    {
        $command = Str::upper(trim($text));
        if ($run['authorId'] !== $user->id)
        {
            abort_unless($run['shared'], 403);
            abort_if(str_starts_with($command, 'APROBAR VIDEO') || $command === 'PEDIR VOTOS', 403);
            $feedback = collect($run['feedback'])->keyBy('userId');
            $previous = $feedback->get($user->id);
            $feedback->put($user->id, [
                'userId' => $user->id, 'name' => $user->name,
                'vote' => match ($command)
                {
                    'A FAVOR' => 'yes',
                    'EN CONTRA' => 'no',
                    default => $previous['vote'] ?? null,
                },
                'comment' => in_array($command, ['A FAVOR', 'EN CONTRA'], true) ? ($previous['comment'] ?? null) : $text,
            ]);
            $run['feedback'] = $feedback->values()->all();

            return $run;
        }

        abort_unless($manager, 403);
        $run['version']++;
        if ($command === 'PEDIR VOTOS')
        {
            abort_if($run['shared'], 409);
            $run['shared'] = true;

            return $run;
        }
        if (preg_match('/^APROBAR VIDEO(?: CON MOVIMIENTO:\s*([1-3](?:\s*,\s*[1-3]){0,2}))?$/D', $command, $matches))
        {
            if (isset($matches[1]))
            {
                if (! GrokImagineVideoService::available())
                {
                    throw ValidationException::withMessages(['text' => 'Grok Imagine no está configurado. Usá APROBAR VIDEO para mantener los planos fijos.']);
                }
                $numbers = array_map('intval', explode(',', $matches[1]));
                if (count(array_unique($numbers)) !== count($numbers))
                {
                    throw ValidationException::withMessages(['text' => 'Indicá cada escena una sola vez. Ejemplo: APROBAR VIDEO CON MOVIMIENTO: 1,3.']);
                }
                foreach ($numbers as $number)
                {
                    $run['storyboard']['scenes'][$number - 1]['motion'] = true;
                }
            }
            $run['approvedBy'] = $user->id;
            $run['approvedAt'] = now()->toIso8601String();
            $run['stage'] = 'production';
            $run['videoId'] = (string) Str::uuid();
        } elseif (Str::startsWith($command, 'CAMBIOS:') && filled(Str::after($text, ':')))
        {
            $run['stage'] = 'storyboard';
            $run['changes'] = trim(Str::after($text, ':'));
            $run['shared'] = false;
            $run['feedback'] = [];
        } else
        {
            throw ValidationException::withMessages(['text' => 'Usá APROBAR VIDEO, PEDIR VOTOS o CAMBIOS: seguido de tus indicaciones.']);
        }
        $run['state'] = 'queued';
        $run['peerId'] = $run['peer'] = null;

        return $run;
    }

    public function render(int $teamId, array $run): array
    {
        if (! isset($run['approvedBy'], $run['approvedAt'], $run['storyboard'], $run['videoId']) || $run['approvedBy'] !== $run['authorId'])
        {
            throw new RuntimeException('Missing storyboard approval.');
        }
        $videos = app(PaidAdVideoGenerationService::class);
        $videos->render($teamId, $run['videoId'], $run['storyboard']);
        $status = $videos->status($teamId, $run['videoId']);
        if (($status['status'] ?? null) !== 'ready' || empty($status['asset']['url']))
        {
            throw new RuntimeException('The video asset is not ready.');
        }

        return ['stage' => 'completed', 'video' => $status['asset'], 'result' => 'Video finalizado: '.$status['asset']['url']];
    }

    public function present(array $run, User $viewer, bool $manager): array
    {
        if (! isset($run['stage']))
        {
            return $run;
        }
        $run['avatarId'] = $run['authorId'];
        $run['progress'] = match ($run['state'])
        {
            'queued' => 'En cola',
            'working' => $run['stage'] === 'production'
                ? (app(PaidAdVideoGenerationService::class)->status($viewer->currentTeam->id, $run['videoId'])['message'] ?? 'Produciendo el video')
                : 'Preparando el storyboard',
            'waiting' => $this->isReview($run) ? 'Storyboard pendiente de aprobación' : 'Esperando respuesta',
            'done' => 'Video finalizado',
            'failed' => 'No se pudo completar el encargo',
            default => 'Cancelado',
        };
        if (! $this->isReview($run))
        {
            return $run;
        }
        $board = $run['storyboard'];
        $lines = ['Storyboard · '.$board['headline'], $board['body']];
        foreach ($board['scenes'] as $index => $scene)
        {
            $lines[] = ($index + 1).'. '.$scene['caption']."\nPlano: ".$scene['visual']."\nVoz: ".$scene['spoken'];
        }
        $author = $run['authorId'] === $viewer->id;
        if ($run['shared'])
        {
            $run['bubble'] = '¿Qué te parece el storyboard? Dejá tu voto o comentario.';
            if (! $author)
            {
                $run['peerId'] = $viewer->id;
                $run['peer'] = $viewer->name;
                $lines[] = 'Respondé A FAVOR, EN CONTRA o escribí un comentario. Podés actualizar tu respuesta.';
            }
            if (! $manager)
            {
                $run = Arr::only($run, ['departmentId', 'department', 'version', 'state', 'stage', 'author', 'authorId',
                    'avatarId', 'bubble', 'storyboard', 'peerId', 'peer', 'shared', 'feedback', 'progress']);
                $run['brief'] = 'Revisión de storyboard';
                $run['feedback'] = collect($run['feedback'])->where('userId', $viewer->id)->values()->all();
            }
            foreach ($run['feedback'] as $item)
            {
                $vote = match ($item['vote'])
                {
                    'yes' => 'A favor',
                    'no' => 'En contra',
                    default => '',
                };
                $lines[] = $item['name'].': '.implode(' · ', array_filter([$vote, $item['comment']]));
            }
        }
        if ($author)
        {
            if (! $run['shared'])
            {
                $lines[] = 'PEDIR VOTOS comparte el storyboard con el equipo para que vote o comente.';
            }
            $lines[] = 'Respondé CAMBIOS: seguido de tus indicaciones para revisar el guion. APROBAR VIDEO produce el vídeo con planos fijos y consumo de IA. No se publica el anuncio.';
            if (GrokImagineVideoService::available())
            {
                $lines[] = 'Para producirlo con movimiento, indicá las escenas que querés animar. Ejemplo: APROBAR VIDEO CON MOVIMIENTO: 1,3. Cada plano animado suma consumo de Grok Imagine y puede tardar varios minutos.';
            }
        }
        $run['question'] = implode("\n\n", $lines);

        return $run;
    }
}
