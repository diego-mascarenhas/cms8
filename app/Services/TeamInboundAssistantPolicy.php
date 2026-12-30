<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\AssistantSubscriptionService;
use Illuminate\Support\Collection;

/**
 * Inbound WhatsApp assistant rules.
 *
 * Precedence: paid plan → blacklist → per-contact opt-out → team global auto-respond (master) → silent team default → admins-when-off exception.
 * Inbox "Sin asistente" blocks WhatsApp auto-reply even for team admins.
 * A silent team default (no responder) still allows a contact with a pinned prompt.
 * Force-silent overrides those pins without deleting them.
 */
class TeamInboundAssistantPolicy
{
    /**
     * Billing answers per team, cached for the life of this instance. The inbox asks once per
     * conversation, and each miss costs a subscription lookup.
     *
     * @var array<int, bool>
     */
    private array $planInEffect = [];

    public function assistantPlanIsInEffect(Team $team): bool
    {
        if (! config('humano_pricing.require_paid_plan_for_ai', true))
        {
            return true;
        }

        return $this->planInEffect[(int) $team->id] ??= app(AssistantSubscriptionService::class)->teamHasPaidAccessForAi($team);
    }

    public function lockedReason(Team $team): ?string
    {
        return $this->assistantPlanIsInEffect($team) ? null : 'plan';
    }

    /**
     * The plan gates whether the AI actually answers, not whether the team can configure it: the
     * prompt picker stays usable so the line is set up before (or after) the plan is paid.
     *
     * @return array{assistant_inbound_enabled: bool, assistant_toggle_available: bool, assistant_plan_active: bool, assistant_locked_reason: string|null}
     */
    public function presentWhatsAppAssistantState(Team $team, bool $inboundEnabled, bool $toggleAvailable): array
    {
        $planActive = $this->assistantPlanIsInEffect($team);

        return [
            'assistant_inbound_enabled' => $inboundEnabled,
            'assistant_toggle_available' => $toggleAvailable,
            'assistant_plan_active' => $planActive,
            'assistant_locked_reason' => $planActive ? null : 'plan',
        ];
    }

    public function allowsWhatsAppAutoReply(Team $team, ?User $inboundSender = null, ?int $membershipTeamId = null, ?string $inboundSenderPhone = null): bool
    {
        if (! $this->assistantPlanIsInEffect($team))
        {
            return false;
        }

        return $this->autoReplyPreferencesAllow($team, $inboundSender, $membershipTeamId, $inboundSenderPhone);
    }

    /**
     * Everything the team chose (blacklist, master switch, per-contact opt-out) without the billing
     * gate, so the UI can show the configured state while the plan is dormant.
     */
    public function autoReplyPreferencesAllow(Team $team, ?User $inboundSender = null, ?int $membershipTeamId = null, ?string $inboundSenderPhone = null, ?Collection $contactsForPhone = null): bool
    {
        if ($this->isBlacklistedWhatsAppPhone($team, $inboundSenderPhone))
        {
            return false;
        }

        // Inbox "Sin asistente" always wins. An admin answers that chat by hand.
        if ($inboundSenderPhone !== null && ! $this->resolvedContactsAllowAutoReply((int) $team->id, $inboundSenderPhone, $contactsForPhone))
        {
            return false;
        }

        $teamAutoRespond = filter_var($team->getSetting('assistant_auto_respond', '1'), FILTER_VALIDATE_BOOLEAN);

        if (! $teamAutoRespond)
        {
            if (! filter_var($team->getSetting('assistant_auto_respond_admins_when_off', '0'), FILTER_VALIDATE_BOOLEAN))
            {
                return false;
            }

            return $this->inboundSenderIsTeamAdministrator($inboundSender, $membershipTeamId ?? (int) $team->id);
        }

        $siteAssistant = app(TeamSiteAssistantPromptService::class);
        if ($siteAssistant->isForceSilent($team))
        {
            return false;
        }

        if ($siteAssistant->isSilentDefault($team)
                && ! $this->resolvedContactsHavePinnedInboundPrompt((int) $team->id, $inboundSenderPhone, $contactsForPhone))
        {
            return false;
        }

        return true;
    }

    /**
     * A connected WhatsApp on another team is usually a person, not a bot.
     * Skip only when that other team has a configured inbound bot that would answer us.
     * Internal sales lines and chats with a pinned prompt still answer.
     */
    public function shouldSkipLinkedPeerAutoReply(Team $team, ?string $inboundSenderPhone, ?int $peerTeamId = null): bool
    {
        if (in_array((int) $team->id, config('humano_pricing.plan_access_team_ids', []), true))
        {
            return false;
        }

        if ($this->contactHasPinnedInboundPrompt((int) $team->id, $inboundSenderPhone))
        {
            return false;
        }

        if ($peerTeamId === null || $peerTeamId < 1)
        {
            return false;
        }

        $peer = Team::withoutGlobalScopes()->find($peerTeamId);
        if ($peer === null || ! $this->teamHasConfiguredInboundBot($peer))
        {
            return false;
        }

        $ourNumber = preg_replace('/\D/', '', (string) $team->getWhatsAppFrom());

        return $this->allowsWhatsAppAutoReply(
            $peer,
            null,
            (int) $peer->id,
            $ourNumber !== '' ? $ourNumber : null,
        );
    }

    /**
     * True when the team turned inbound auto-reply on and chose a default prompt.
     * Empty / Sin asistente means a person answers that line.
     */
    public function teamHasConfiguredInboundBot(Team $team): bool
    {
        if (! filter_var($team->getSetting('assistant_auto_respond', '1'), FILTER_VALIDATE_BOOLEAN))
        {
            return false;
        }

        $key = app(TeamSiteAssistantPromptService::class)->selectedRoutingKey($team);

        return $key !== null && ! TeamSiteAssistantPromptService::isReservedOffKey($key);
    }

    /**
     * Returns false only when a CRM contact exists for the phone AND has explicitly disabled assistant auto-reply.
     * If no contact is found the default is true (allow).
     */
    public function contactAllowsAutoReply(int $teamId, string $phone): bool
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '')
        {
            return true;
        }

        $contacts = app(UserResolverService::class)->findContactsInTeamByPhone($teamId, $digits);

        return $this->contactsAllowAutoReply($contacts);
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     */
    private function contactsAllowAutoReply(Collection $contacts): bool
    {
        if ($contacts->isEmpty())
        {
            return true;
        }

        return $contacts->every(fn ($contact) => $contact->allowsInboundChatAssistant());
    }

    /**
     * @param  Collection<int, Contact>|null  $contactsForPhone
     */
    private function resolvedContactsAllowAutoReply(int $teamId, string $phone, ?Collection $contactsForPhone): bool
    {
        if ($contactsForPhone !== null)
        {
            return $this->contactsAllowAutoReply($contactsForPhone);
        }

        return $this->contactAllowsAutoReply($teamId, $phone);
    }

    /**
     * True only when this phone has a CRM contact with a pinned inbound prompt.
     * Unknown numbers and Automático contacts follow the team default.
     */
    public function contactHasPinnedInboundPrompt(int $teamId, ?string $phone): bool
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '')
        {
            return false;
        }

        $contact = app(UserResolverService::class)->findContactInTeamByPhone($teamId, $digits);

        return $contact !== null && $contact->inboundChatAssistantPromptKey() !== null;
    }

    /**
     * @param  Collection<int, Contact>|null  $contactsForPhone
     */
    private function resolvedContactsHavePinnedInboundPrompt(int $teamId, ?string $phone, ?Collection $contactsForPhone): bool
    {
        if ($contactsForPhone !== null)
        {
            $contact = $contactsForPhone->first();

            return $contact !== null && $contact->inboundChatAssistantPromptKey() !== null;
        }

        return $this->contactHasPinnedInboundPrompt($teamId, $phone);
    }

    public function isBlacklistedWhatsAppPhone(Team $team, ?string $phone): bool
    {
        $normalizedSenderPhone = preg_replace('/\D/', '', (string) $phone);
        if ($normalizedSenderPhone === '')
        {
            return false;
        }

        $rawBlacklist = $this->whatsAppBlacklistNumbers($team);
        if (! is_string($rawBlacklist) || trim($rawBlacklist) === '')
        {
            return false;
        }

        $items = preg_split('/[\r\n,;]+/', $rawBlacklist) ?: [];

        foreach ($items as $item)
        {
            $normalizedItem = preg_replace('/\D/', '', (string) $item);
            if ($normalizedItem === '')
            {
                continue;
            }

            if ($normalizedItem === $normalizedSenderPhone)
            {
                return true;
            }

            if (strlen($normalizedItem) > 9 && strlen($normalizedSenderPhone) > 9)
            {
                if (substr($normalizedItem, -9) === substr($normalizedSenderPhone, -9))
                {
                    return true;
                }
            }
        }

        return false;
    }

    private function whatsAppBlacklistNumbers(Team $team): mixed
    {
        if ($team->relationLoaded('settings') && $team->settings->firstWhere('key', 'assistant_whatsapp_blacklist_numbers') === null)
        {
            return $team->settings()->where('key', 'assistant_whatsapp_blacklist_numbers')->value('value') ?? '';
        }

        return $team->getSetting('assistant_whatsapp_blacklist_numbers', '');
    }

    /**
     * Admins and editors of this team. A Spatie admin of another workspace is not an admin here.
     */
    public function inboundSenderIsTeamAdministrator(?User $user, int $teamId): bool
    {
        if ($user === null)
        {
            return false;
        }

        $team = Team::withoutGlobalScopes()->find($teamId);

        return $user->hasRoleOnTeam($team, ['root', 'admin', 'editor']);
    }
}
