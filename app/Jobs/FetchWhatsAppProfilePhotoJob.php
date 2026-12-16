<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\Team;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppProfilePhotoStore;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FetchWhatsAppProfilePhotoJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(
        public int $teamId,
        public string $phone,
        public ?string $photoUrl = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->teamId.':'.$this->phone;
    }

    public static function dispatchForContact(Contact $contact): void
    {
        $phone = $contact->whatsAppAvatarPhoneToFetch();
        if ($phone !== null)
        {
            static::dispatchForPhone((int) $contact->team_id, $phone);
        }
    }

    public static function dispatchForPhone(int $teamId, string $phone, ?string $photoUrl = null): bool
    {
        try
        {
            $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
            if ($teamId < 1 || ! app(WhatsAppProfilePhotoStore::class)->shouldFetch($teamId, $digits))
            {
                return false;
            }

            if (config('queue.default') === 'sync')
            {
                static::dispatch($teamId, $digits, $photoUrl)->afterResponse();
            } else
            {
                static::dispatch($teamId, $digits, $photoUrl);
            }

            return true;
        } catch (\Throwable $exception)
        {
            report($exception);

            return false;
        }
    }

    public function handle(WhatsAppProfilePhotoStore $store): void
    {
        $digits = preg_replace('/[^0-9]/', '', $this->phone) ?? '';
        if (! $store->shouldFetch($this->teamId, $digits))
        {
            return;
        }

        if ($this->photoUrl !== null)
        {
            $store->storeFromUrl($this->teamId, $digits, $this->photoUrl);

            return;
        }

        $team = Team::withoutGlobalScopes()->find($this->teamId);
        $baseUrl = $team?->getWhatsAppServiceBaseUrl() ?? '';
        if ($team === null || ! $team->usesLocalWhatsApp() || $baseUrl === '')
        {
            return;
        }

        $gateway = new LocalWhatsAppGateway(
            $baseUrl,
            config('whatsapp.local.webhook_secret'),
            $this->teamId,
        );

        $store->hydrateFromGateway($gateway, $this->teamId, [$digits]);
    }
}
