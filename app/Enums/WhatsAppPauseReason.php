<?php

namespace App\Enums;

enum WhatsAppPauseReason: string
{
    case AutomatedSender = 'automated_sender';
    case RepeatedExchange = 'repeated_exchange';
    case RegistrationFailures = 'registration_failures';

    public function description(): string
    {
        return match ($this)
        {
            self::AutomatedSender => 'El mensaje se identifica como una respuesta automática o de un asistente virtual.',
            self::RepeatedExchange => 'El contacto repitió el mismo mensaje tres veces en cinco minutos, pese a recibir dos respuestas automáticas.',
            self::RegistrationFailures => 'El contacto acumuló tres intentos fallidos en el mismo paso del registro.',
        };
    }
}
