<?php

namespace App\Notifications;

use App\Support\GrowhitGameMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GrowhitGameAccess extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $link,
        public string $kind = 'access',
        public ?string $inviterName = null,
        public ?string $teamName = null,
        public ?string $positionName = null,
        public ?string $areaName = null,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $subject = match ($this->kind)
        {
            'referral' => ($this->inviterName ?: 'Alguien').' te invita a jugar Growhit Game',
            'teammate' => 'Te suman a '.($this->teamName ?: 'la oficina').' en Growhit Game',
            default => '¡Tocá para jugar! Tu oficina en Growhit Game te espera',
        };

        return (new MailMessage)
            ->subject($subject)
            ->from((string) config('mail.from.address'), 'Growhit Game')
            ->view('emails.growhit-game-access', array_merge(GrowhitGameMail::viewData(), [
                'link' => $this->link,
                'kind' => $this->kind,
                'inviterName' => $this->inviterName,
                'teamName' => $this->teamName,
                'positionName' => $this->positionName,
                'areaName' => $this->areaName,
            ]));
    }
}
