<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GrowhitGameAccess extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $link) {}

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
        $gameUrl = rtrim((string) config('growhit.game_url', 'https://play.growhit.net'), '/');
        $sprite = static fn (string $name): string => asset('homes/growhit/img/game/pixel-'.$name.'.png');

        return (new MailMessage)
            ->subject('¡Tocá para jugar! Tu oficina en Growhit Game te espera')
            ->from((string) config('mail.from.address'), 'Growhit Game')
            ->view('emails.growhit-game-access', [
                'link' => $this->link,
                'logoUrl' => asset('homes/growhit/img/growhit-logo-white-hd.png'),
                'gameUrl' => $gameUrl,
                'sprites' => [
                    'star' => $sprite('star'),
                    'office' => $sprite('office'),
                    'people' => $sprite('people'),
                    'projects' => $sprite('projects'),
                    'orders' => $sprite('orders'),
                    'credits' => $sprite('credits'),
                ],
                'footerLogos' => [
                    'revisionalpha' => asset('homes/growhit/img/logo-revision-alpha-red-white-email.png'),
                ],
            ]);
    }
}
