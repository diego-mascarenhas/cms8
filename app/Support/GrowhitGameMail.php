<?php

namespace App\Support;

class GrowhitGameMail
{
    /**
     * Shared artwork for every mail that leaves Growhit Game.
     *
     * @return array{
     *     logoUrl: string,
     *     gameUrl: string,
     *     sprites: array<string, string>,
     *     footerLogos: array{revisionalpha: string}
     * }
     */
    public static function viewData(): array
    {
        $sprite = static fn (string $name): string => asset('homes/growhit/img/game/pixel-'.$name.'.png');

        return [
            'logoUrl' => asset('homes/growhit/img/growhit-logo-white-hd.png'),
            'gameUrl' => rtrim((string) config('growhit.game_url', 'https://play.growhit.net'), '/'),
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
        ];
    }
}
