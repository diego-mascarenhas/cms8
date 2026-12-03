<?php

namespace App\Enums;

enum AssistantCapabilityRequestStatus: string
{
    case New = 'new';
    case Planned = 'planned';
    case Shipped = 'shipped';
    case WontFix = 'wontfix';

    public function label(): string
    {
        return match ($this)
        {
            self::New => __('Nuevo'),
            self::Planned => __('Planificado'),
            self::Shipped => __('Entregado'),
            self::WontFix => __('No se hará'),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
