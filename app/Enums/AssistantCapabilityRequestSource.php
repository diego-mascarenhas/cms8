<?php

namespace App\Enums;

enum AssistantCapabilityRequestSource: string
{
    case Manual = 'manual';
    case AutoRefusal = 'auto_refusal';
    case UnknownTool = 'unknown_tool';
    case ThumbsDown = 'thumbs_down';

    public function label(): string
    {
        return match ($this)
        {
            self::Manual => __('Manual'),
            self::AutoRefusal => __('Negativa auto'),
            self::UnknownTool => __('Tool desconocida'),
            self::ThumbsDown => __('Thumbs down'),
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
