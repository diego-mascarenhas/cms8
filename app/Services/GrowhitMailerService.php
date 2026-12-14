<?php

namespace App\Services;

use App\Models\Message;
use App\Models\Team;
use App\Services\Mail\CampaignMessageApiService;
use App\Services\Mail\MailerNewsGenerationService;
use Illuminate\Support\Str;

class GrowhitMailerService
{
    public function __construct(
        private MailerNewsGenerationService $generator,
        private CampaignMessageApiService $campaigns,
    ) {}

    public function parseMessageId(string $value): ?int
    {
        $value = trim($value);
        if (preg_match('/\A[1-9]\d{0,9}\z/', $value) === 1)
        {
            return (int) $value;
        }

        if (preg_match('~(?:^|[/?])(?:messages|message)/([1-9]\\d{0,9})(?:[/?#]|$)~i', $value, $matches) === 1)
        {
            return (int) $matches[1];
        }

        return null;
    }

    public function editorUrl(int $id): string
    {
        $base = rtrim((string) config('services.mailer.url', 'https://mailer.idoneo.dev'), '/');

        return $base.'/messages/'.$id;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return array{id: int, name: string, url: string, status: string}
     */
    public function prepare(Team $team, array $brief): array
    {
        app(\App\Services\Billing\AiWallet::class)->assertCanSpend($team->id);
        $news = $this->generator->generate($team, $brief, false);
        $name = Str::limit(trim((string) ($news['name'] ?? '')), 255, '');
        $text = trim((string) ($news['text'] ?? ''));
        $html = trim((string) ($news['html'] ?? ''));
        abort_unless($name !== '' && $text !== '', 422, __('No se pudo armar el newsletter. Probá de nuevo.'));

        $message = Message::query()->create([
            'team_id' => $team->id,
            'name' => $name,
            'text' => $text,
            'mail_html' => $html !== '' ? $html : null,
            'type_id' => 1,
            'status_id' => 0,
        ]);

        return $this->payload($message);
    }

    /**
     * @return array{id: int, name: string, url: string, status: string}
     */
    public function import(Team $team, string $value): array
    {
        $id = $this->parseMessageId($value);
        abort_unless($id, 422, __('Pegá la URL o el número de un newsletter de Mailer.'));
        $message = $this->campaigns->findForTeam($team, $id);
        abort_unless($message, 404, __('Ese newsletter no está en el equipo activo.'));

        return $this->payload($message);
    }

    /**
     * @return array{id: int, name: string, url: string, status: string}
     */
    private function payload(Message $message): array
    {
        return [
            'id' => (int) $message->id,
            'name' => (string) $message->name,
            'url' => $this->editorUrl((int) $message->id),
            'status' => $message->status_id ? 'sending' : 'draft',
        ];
    }
}
