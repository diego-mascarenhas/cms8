<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\MeetingReport;
use App\Models\Team;
use App\Models\TeamSetting;
use App\Services\TeamInboundAssistantPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class WhatsAppMeetingContributionService
{
    private const COMMAND = '/^#reuni[oó]n\b/iu';

    private const VOICE = '/^(?:\[audio\]\s*:\s*)?publicar en reuni[oó]n[,:. ]+\s*(\pL{4,24})[,:. ]+\s*(.+)$/isu';

    /** Consume reserved commands before logging, assistant replies or document ingestion. */
    public function consume(Request $request, array $payload): bool
    {
        $body = $payload['body'] ?? $payload['message'] ?? $payload['text'] ?? '';
        $body = is_string($body) ? trim($body) : '';
        $voice = ($payload['transcribed_audio'] ?? false) === true;
        if (! preg_match(self::COMMAND, $body) && ! ($voice && preg_match(self::VOICE, $body)))
        {
            return false;
        }

        $secret = config('whatsapp.local.webhook_secret');
        $from = $payload['from'] ?? null;
        $to = $payload['to'] ?? null;
        $sid = $payload['id'] ?? $payload['messageId'] ?? null;
        $teamId = $payload['team_id'] ?? null;
        if (! is_string($secret) || trim($secret) === '' || ! hash_equals($secret, (string) $request->header('X-Webhook-Secret'))
            || ($payload['is_direct_chat'] ?? null) !== true
            || ! empty($payload['from_me']) || ! empty($payload['is_group']) || ! empty($payload['media_base64'])
            || ! is_string($from) || ! preg_match('/^[0-9]{8,16}$/D', $from)
            || ! is_string($to) || ! preg_match('/^[0-9]{8,16}$/D', $to) || $to === $from
            || ! is_string($sid) || ! preg_match('/^[a-zA-Z0-9_.:-]{1,255}$/D', $sid)
            || (! is_int($teamId) && ! is_string($teamId)) || ! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $teamId)
            || ($request->route('hash') !== null && $request->route('hash') !== Team::generateTeamHash($teamId)))
        {
            return true;
        }

        $key = 'meeting-whatsapp:'.hash('sha256', $teamId.':'.$to.':'.$from);
        RateLimiter::attempt($key, 10, function () use ($teamId, $from, $to, $sid, $body, $voice, $payload): void
        {
            $team = Team::query()->find($teamId);
            if (! $team || ! $team->usesLocalWhatsApp() || ! $team->hasModule('meetings')
                || ! $this->ownsLine($team, $to)
                || app(TeamInboundAssistantPolicy::class)->isBlacklistedWhatsAppPhone($team, $from))
            {
                return;
            }

            $team->getConnection()->transaction(function () use ($team, $from, $to, $sid, $body, $voice, $payload): void
            {
                $message = Conversation::query()->firstOrCreate(['message_sid' => $sid], [
                    'channel' => 'whatsapp', 'direction' => 'inbound', 'status' => 'received',
                    'from' => $from, 'to' => $to, 'body' => '[Reunión]',
                    'metadata' => $voice ? ['TranscribedAudio' => '1', 'transcription_usage' => $payload['transcription_usage'] ?? null] : [],
                ]);
                if (! $message->wasRecentlyCreated)
                {
                    return;
                }

                $entry = $voice
                    ? $this->voiceEntry($team, $message, $body)
                    : $this->textEntry($team, $message, $body);
                if (! $entry)
                {
                    return;
                }

                [$report, $text] = $entry;
                if ($text === '' || mb_strlen($text) > 2000 || str_contains($text, "\0")
                    || str_contains($text, $report->public_token) || str_contains($text, '/informe-reunion/'))
                {
                    return;
                }

                $message->update(['body' => $text]);
                $report->contributions()->create([
                    'team_id' => $team->id, 'user_id' => null, 'channel' => 'whatsapp',
                    'author' => 'Participante externo', 'text' => $text, 'occurred_at' => now(),
                ]);
            });
        });

        return true;
    }

    /** @return array{MeetingReport, string}|null */
    private function textEntry(Team $team, Conversation $message, string $body): ?array
    {
        if (! preg_match('/^#reuni[oó]n\s+(\S+)\s+(.+)$/isu', $body, $parts)
            || ! preg_match('~/([A-Za-z0-9]{64})$~D', $parts[1], $link)
            || $parts[1] !== route('meeting-report.public', ['token' => $link[1]]))
        {
            return null;
        }

        $report = $this->openReport($team, 'public_token', $link[1]);
        if (! $report || ! hash_equals($report->public_token, $link[1]))
        {
            return null;
        }

        $text = trim($parts[2]);
        if (! str_starts_with(mb_strtolower($text), '/audio'))
        {
            return [$report, $text];
        }

        if (preg_match('/^\/audio\s+(\pL{4,24})$/iuD', $text, $keyword))
        {
            $message->update(['metadata' => ['meeting_voice' => [
                'report' => $report->id,
                'signature' => $this->signature($message, $report, $keyword[1]),
            ]]]);
        }

        return null;
    }

    /** @return array{MeetingReport, string}|null */
    private function voiceEntry(Team $team, Conversation $message, string $body): ?array
    {
        if (! preg_match(self::VOICE, $body, $parts) || trim($parts[2]) === '')
        {
            return null;
        }

        $previous = Conversation::query()->where('channel', 'whatsapp')->where('direction', 'inbound')
            ->where('from', $message->from)->where('to', $message->to)->where('id', '<', $message->id)
            ->latest('id')->lockForUpdate()->first();
        $pending = $previous?->metadata['meeting_voice'] ?? null;
        if (! is_int($pending['report'] ?? null) || ! is_string($pending['signature'] ?? null)
            || $previous->isDeleted() || $previous->deleted_at || ! $previous->created_at
            || $previous->created_at->lte(now()->subMinutes(5)))
        {
            return null;
        }

        $report = $this->openReport($team, 'id', $pending['report']);
        if (! $report || ! hash_equals($pending['signature'], $this->signature($previous, $report, $parts[1])))
        {
            return null;
        }

        $previous->update(['metadata' => []]);

        return [$report, '[Audio]: '.trim($parts[2])];
    }

    private function ownsLine(Team $team, string $to): bool
    {
        if (preg_replace('/\D/', '', (string) $team->getWhatsAppFrom()) !== $to)
        {
            return false;
        }

        return ! TeamSetting::query()->whereIn('key', ['whatsapp_from', 'twilio_whatsapp_from'])
            ->where('team_id', '!=', $team->id)->whereNotNull('value')->get()
            ->contains(fn (TeamSetting $setting): bool => preg_replace('/\D/', '', (string) $setting->value) === $to);
    }

    private function openReport(Team $team, string $column, int|string $value): ?MeetingReport
    {
        $report = MeetingReport::query()->select(['id', 'team_id', 'public_token', 'expires_at'])
            ->where('team_id', $team->id)->where($column, $value)
            ->where('allow_comments', true)->whereNull('password_hash')->whereNotNull('public_token')
            ->lockForUpdate()->first();

        return $report?->expires_at?->lte(now()) ? null : $report;
    }

    /** The inbox also accepts other providers' metadata. Only this exact opt-in can arm one voice note. */
    private function signature(Conversation $message, MeetingReport $report, string $keyword): string
    {
        return hash_hmac('sha256', implode(':', [
            $message->id, $message->from, $message->to, $report->team_id, $report->id,
            $report->public_token, mb_strtolower($keyword),
        ]), config('app.key'));
    }
}
