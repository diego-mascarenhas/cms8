<?php

namespace App\Services;

use App\Mail\SiteAssistantChatLinkMail;
use App\Models\Automation;
use App\Models\AutomationFlowSession;
use App\Models\Contact;
use App\Models\Team;
use App\Models\User;
use App\Support\SpamRegistrationName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

class SiteAssistantChatLinkService
{
    public function __construct(
        protected SiteAssistantVisitorIdentityService $identity,
        protected SiteAssistantConversationService $conversations,
        protected TeamClientContextActivator $clients,
    ) {}

    /**
     * @return array{email: string, name: string, session_key: string, intent: string|null, messages: list<array{role: string, body: string}>}|null
     */
    public function consume(string $token): ?array
    {
        $token = trim($token);
        if ($token === '')
        {
            return null;
        }

        $payload = Cache::pull($this->cacheKey($token));
        if (! is_array($payload))
        {
            return null;
        }

        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $sessionKey = trim((string) ($payload['session_key'] ?? ''));
        if ($email === '' || $sessionKey === '')
        {
            return null;
        }

        return [
            'email' => $email,
            'name' => trim((string) ($payload['name'] ?? '')),
            'session_key' => $sessionKey,
            'intent' => $this->intent($payload['intent'] ?? null),
            'messages' => $this->visibleMessages($payload['messages'] ?? null)
                ?: $this->messages((int) ($payload['automation_id'] ?? 0), $sessionKey),
        ];
    }

    public function send(Team $team, string $email, string $sessionKey, ?string $name = null, ?string $intent = null, ?string $visitorMessage = null, ?string $assistantMessage = null, ?array $transcript = null, ?string $appUrl = null): void
    {
        $email = strtolower(trim($email));
        $sessionKey = trim($sessionKey);
        if ($email === '' || $sessionKey === '')
        {
            throw new RuntimeException('Faltan el email o la charla.');
        }

        $intent = $this->intent($intent);
        $user = $this->account($team, $email, $name);
        $automationId = $this->keepHistory($team, $user, $email, $sessionKey, $name, $intent);
        $token = Str::random(48);
        Cache::put($this->cacheKey($token), [
            'email' => $email,
            'name' => $user->name,
            'session_key' => $sessionKey,
            'intent' => $intent,
            'user_id' => $user->id,
            'automation_id' => $automationId,
            'messages' => $this->visibleMessages($transcript),
        ], now()->addMinutes(20));

        $base = $this->appUrl($appUrl);
        $url = $base.'/asistente/continuar/'.$token;
        $previousUrl = config('services.revisionalpha.url');
        config(['services.revisionalpha.url' => $base]);
        $mailer = app()->environment('local') ? 'mailpit' : (string) config('mail.default');

        try
        {
            Mail::mailer($mailer)->to($email)->send(new SiteAssistantChatLinkMail($email, $url));
        } finally
        {
            config(['services.revisionalpha.url' => $previousUrl]);
        }
        $this->recordExchange($team, $user, $sessionKey, $visitorMessage, $assistantMessage);
    }

    private function appUrl(?string $appUrl): string
    {
        $appUrl = rtrim(trim((string) $appUrl), '/');
        $scheme = strtolower((string) parse_url($appUrl, PHP_URL_SCHEME));
        $host = (string) parse_url($appUrl, PHP_URL_HOST);

        if (! in_array($scheme, ['http', 'https'], true) || $host === '')
        {
            return rtrim((string) config('services.revisionalpha.url'), '/');
        }

        return $appUrl;
    }

    private function account(Team $team, string $email, ?string $name): User
    {
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user === null)
        {
            $user = User::query()->create([
                'name' => $this->accountName($name, $email),
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $personal = $user->ownedTeams()->save(Team::forceCreate([
                'user_id' => $user->id,
                'name' => $user->name,
                'personal_team' => true,
            ]));
            $user->forceFill(['current_team_id' => $personal->id])->save();
        }

        $this->clients->ensureClientMembership($user, (int) $team->id);

        return $user;
    }

    private function accountName(?string $name, string $email): string
    {
        $name = trim((string) $name);
        if ($name === '' || SpamRegistrationName::isRandomToken($name))
        {
            $name = Str::before($email, '@');
        }

        return mb_substr($name, 0, 255);
    }

    private function keepHistory(Team $team, User $user, string $email, string $sessionKey, ?string $name, ?string $intent): ?int
    {
        $automation = Automation::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('slug', TeamSiteAssistantPromptService::EMBED_SLUG)
            ->first();
        if ($automation === null)
        {
            return null;
        }

        $record = $this->identity->identify(
            $automation,
            $sessionKey,
            $email,
            $name,
            null,
            null,
            null,
            $intent,
        );
        $contactId = (int) ($record['contact_id'] ?? 0);
        if ($contactId > 0)
        {
            $contact = Contact::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->find($contactId);
            if ($contact && $contact->user_id === null)
            {
                $contact->forceFill(['user_id' => $user->id])->save();
            }
        }

        $session = AutomationFlowSession::query()
            ->where('automation_id', $automation->id)
            ->where('external_key', $sessionKey)
            ->first();
        if ($session)
        {
            $meta = is_array($session->meta) ? $session->meta : [];
            $meta['portal_user_id'] = $user->id;
            $session->meta = $meta;
            $session->save();
        }

        return (int) $automation->id;
    }

    private function recordExchange(Team $team, User $user, string $sessionKey, ?string $visitorMessage, ?string $assistantMessage): void
    {
        $visitorMessage = trim((string) $visitorMessage);
        $assistantMessage = trim((string) $assistantMessage);
        if ($visitorMessage === '' || $assistantMessage === '')
        {
            return;
        }

        $automation = Automation::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('slug', TeamSiteAssistantPromptService::EMBED_SLUG)
            ->first();
        if ($automation === null)
        {
            return;
        }

        $this->conversations->recordTurn($automation, $sessionKey, $visitorMessage, $assistantMessage, 'web');
        $session = AutomationFlowSession::query()
            ->where('automation_id', $automation->id)
            ->where('external_key', $sessionKey)
            ->first();
        if ($session)
        {
            $meta = is_array($session->meta) ? $session->meta : [];
            $meta['portal_user_id'] = $user->id;
            $session->meta = $meta;
            $session->save();
        }
    }

    /**
     * @return list<array{role: string, body: string}>
     */
    private function visibleMessages(mixed $messages): array
    {
        if (! is_array($messages))
        {
            return [];
        }

        $turns = [];
        foreach ($messages as $turn)
        {
            if (! is_array($turn) || ! in_array($turn['role'] ?? '', ['user', 'assistant'], true))
            {
                continue;
            }
            $body = trim((string) ($turn['body'] ?? ''));
            if ($body === '')
            {
                continue;
            }
            $turns[] = ['role' => $turn['role'], 'body' => $body];
        }

        return array_slice($turns, -40);
    }

    /**
     * @return list<array{role: string, body: string}>
     */
    private function messages(int $automationId, string $sessionKey): array
    {
        if ($automationId < 1)
        {
            return [];
        }

        $automation = Automation::withoutGlobalScope('team')->find($automationId);
        if ($automation === null)
        {
            return [];
        }

        $turns = [];
        foreach ($this->conversations->publicMessagesForSession($automation, $sessionKey) as $message)
        {
            $body = trim((string) ($message['body'] ?? ''));
            if ($body === '')
            {
                continue;
            }
            $role = ($message['role'] ?? '') === 'visitor' ? 'user' : 'assistant';
            $turns[] = ['role' => $role, 'body' => $body];
        }

        return array_slice($turns, -40);
    }

    private function intent(mixed $intent): ?string
    {
        $intent = strtolower(trim((string) $intent));
        if (! in_array($intent, ['facturas', 'hosting', 'chat'], true))
        {
            return null;
        }

        return $intent;
    }

    private function cacheKey(string $token): string
    {
        return 'site-assistant-chat-link:'.hash('sha256', $token);
    }
}
