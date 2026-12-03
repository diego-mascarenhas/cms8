<?php

namespace App\Enums;

enum AssistantCapabilityRequestCategory: string
{
    case Analytics = 'analytics';
    case Crm = 'crm';
    case Billing = 'billing';
    case Other = 'other';

    public function label(): string
    {
        return match ($this)
        {
            self::Analytics => __('Analytics'),
            self::Crm => __('CRM'),
            self::Billing => __('Billing'),
            self::Other => __('Other'),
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
