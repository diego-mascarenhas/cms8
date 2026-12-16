<?php

namespace App\Services\WhatsApp;

use App\Enums\WhatsAppPauseReason;
use App\Mail\WhatsAppAutoReplyPaused;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Team;
use App\Services\TeamInboundAssistantPolicy;
use App\Services\UserResolverService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

final class WhatsAppAutoReplyGuard
{
    private const REGISTRATION_WINDOW_SECONDS = 86400;

    public function isDisabled(int $teamId, string $phone): bool
    {
        return ! app(TeamInboundAssistantPolicy::class)->contactAllowsAutoReply($teamId, $phone);
    }

    public function shouldSkipAutoReply(int $teamId, Conversation $incoming): bool
    {
        $phone = $incoming->from;
        if ($this->isDisabled($teamId, $phone))
        {
            return true;
        }

        $body = Str::squish(mb_strtolower((string) $incoming->body));
        if ($this->identifiesAsAutomated($body))
        {
            $reason = WhatsAppPauseReason::AutomatedSender;
        } elseif (empty($incoming->media) && mb_strlen($body) >= 12 && $this->isRepeatedExchange($incoming, $body))
        {
            $reason = WhatsAppPauseReason::RepeatedExchange;
        } else
        {
            return false;
        }

        $this->disableAssistant($teamId, $phone, $reason);

        return true;
    }

    public function recordRegistrationFailure(int $teamId, string $phone, string $step): bool
    {
        $attempts = RateLimiter::hit($this->key($teamId, $phone).':'.$step, self::REGISTRATION_WINDOW_SECONDS);
        if ($attempts < 3)
        {
            return false;
        }

        $this->disableAssistant($teamId, $phone, WhatsAppPauseReason::RegistrationFailures);

        return true;
    }

    public function clearRegistrationFailures(int $teamId, string $phone, string $step): void
    {
        RateLimiter::clear($this->key($teamId, $phone).':'.$step);
    }

    private function identifiesAsAutomated(string $body): bool
    {
        return preg_match('/^\*+(?:asistente virtual|virtual assistant|chatbot)\*+/u', $body) === 1
            || preg_match('/^(?:asistente virtual|virtual assistant|chatbot)\s*[:-]/u', $body) === 1
            || preg_match('/^(?:¡?hola[,!]? )?soy (?:el |tu |un )?asistente virtual\b/u', $body) === 1
            || preg_match('/^\**(?:(?:este es un )?mensaje autom[aá]tico|respuesta autom[aá]tica|automated (?:message|reply))\**(?:[.:!-]|$)/u', $body) === 1;
    }

    private function isRepeatedExchange(Conversation $incoming, string $body): bool
    {
        $previous = Conversation::query()
            ->where('channel', 'whatsapp')
            ->where('id', '<', $incoming->id)
            ->where('created_at', '>=', now()->subMinutes(5))
            ->where(function (Builder $query) use ($incoming): void
            {
                $query->where(['from' => $incoming->from, 'to' => $incoming->to])
                    ->orWhere(['from' => $incoming->to, 'to' => $incoming->from]);
            })
            ->latest('id')
            ->limit(4)
            ->get(['direction', 'body', 'status', 'metadata', 'user_id']);

        if ($previous->pluck('direction')->all() !== ['outbound', 'inbound', 'outbound', 'inbound'])
        {
            return false;
        }

        foreach ([$previous[0], $previous[2]] as $reply)
        {
            if ($reply->user_id !== null || ($reply->metadata['source'] ?? null) === 'whatsapp_phone'
                || ! in_array($reply->status, ['sent', 'delivered', 'read'], true))
            {
                return false;
            }
        }

        return Str::squish(mb_strtolower($previous[1]->body)) === $body
            && Str::squish(mb_strtolower($previous[3]->body)) === $body;
    }

    private function disableAssistant(int $teamId, string $phone, WhatsAppPauseReason $reason): void
    {
        $context = ['team_id' => $teamId, 'phone_suffix' => substr($phone, -4), 'reason' => $reason->value];
        $team = Team::query()->findOrFail($teamId);
        $changed = $team->getConnection()->transaction(function () use ($teamId, $phone, $context): bool
        {
            $resolver = app(UserResolverService::class);
            $contacts = $resolver->findContactsInTeamByPhone($teamId, $phone);
            if ($contacts->isEmpty())
            {
                // A bot may be the first message, before the regular contact creation step.
                Team::query()->lockForUpdate()->findOrFail($teamId);
                $resolver->linkPhoneToContactInTeam($teamId, $phone);
                $contacts = $resolver->findContactsInTeamByPhone($teamId, $phone);
            }

            $locked = Contact::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->whereKey($contacts->pluck('id')->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($locked->isEmpty())
            {
                Log::error('Cannot disable WhatsApp assistant without a contact', $context);

                return false;
            }

            $wasEnabled = $locked->every(fn (Contact $contact): bool => $contact->allowsInboundChatAssistant());
            foreach ($locked as $contact)
            {
                if ($contact->allowsInboundChatAssistant())
                {
                    $contact->setInboundChatAssistantPreference(false);
                }
            }

            return $wasEnabled;
        });

        if (! $changed)
        {
            return;
        }

        $this->clearRegistrationFailures($teamId, $phone, 'name');
        $this->clearRegistrationFailures($teamId, $phone, 'email');
        Log::warning('WhatsApp assistant disabled', $context);

        try
        {
            $recipient = $team->owner?->email ?: config('services.notifications.email');
            if (! filter_var($recipient, FILTER_VALIDATE_EMAIL))
            {
                Log::error('Missing WhatsApp pause notification recipient', $context);

                return;
            }

            Mail::to($recipient)->queue(new WhatsAppAutoReplyPaused($team->name, $phone, $reason));
        } catch (Throwable $exception)
        {
            Log::error('Could not queue WhatsApp pause notification', $context + ['exception' => $exception]);
        }
    }

    private function key(int $teamId, string $phone): string
    {
        return 'whatsapp:registration-failures:'.$teamId.':'.hash('sha256', preg_replace('/\D/', '', $phone));
    }
}
