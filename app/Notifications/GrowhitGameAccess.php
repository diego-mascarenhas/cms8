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
        return (new MailMessage)
            ->subject('Validá tu correo para jugar en Growhit')
            ->greeting('¡Te esperamos en Growhit Game!')
            ->line('Confirmá tu correo para continuar. Si sos nuevo, vas a elegir tu avatar y crear tu equipo.')
            ->action('Validar mi correo', $this->link)
            ->line('Este enlace vence en 30 minutos. Si no lo pediste, ignorá este mensaje.');
    }
}
