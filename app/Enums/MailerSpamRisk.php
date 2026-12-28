<?php

namespace App\Enums;

enum MailerSpamRisk: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public static function fromScore(float $score): self
    {
        return match (true)
        {
            $score >= 5.0 => self::High,
            $score >= 3.0 => self::Medium,
            default => self::Low,
        };
    }
}
