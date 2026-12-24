<?php

namespace App\Support;

class GrowhitGameMail
{
    private const PRODUCTION_APP_HOST = 'admin.idoneo.dev';

    private const PRODUCTION_GAME_URL = 'https://play.growhit.net';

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
        $sprite = static fn (string $name): string => self::asset('homes/growhit/img/game/pixel-'.$name.'.png');

        return [
            'logoUrl' => self::asset('homes/growhit/img/growhit-logo-white-hd.png'),
            'gameUrl' => self::gameUrl(),
            'sprites' => [
                'star' => $sprite('star'),
                'office' => $sprite('office'),
                'people' => $sprite('people'),
                'projects' => $sprite('projects'),
                'orders' => $sprite('orders'),
                'credits' => $sprite('credits'),
            ],
            'footerLogos' => [
                'revisionalpha' => self::asset('homes/growhit/img/logo-revision-alpha-red-white-email.png'),
            ],
        ];
    }

    public static function publicAppUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function gameUrl(): string
    {
        $configured = rtrim((string) config('growhit.game_url', self::PRODUCTION_GAME_URL), '/');

        return $configured !== '' ? $configured : self::PRODUCTION_GAME_URL;
    }

    public static function isProductionAppUrl(): bool
    {
        return self::appHost() === self::PRODUCTION_APP_HOST;
    }

    public static function allowsLocalGameOrigin(): bool
    {
        if (self::isProductionAppUrl())
        {
            return false;
        }

        $host = self::appHost();

        return app()->environment('local', 'testing', 'staging')
            || $host === 'staging.idoneo.dev'
            || $host === 'localhost'
            || $host === '127.0.0.1'
            || str_ends_with($host, '.test');
    }

    public static function asset(string $path): string
    {
        return self::publicAppUrl().'/'.ltrim($path, '/');
    }

    private static function appHost(): string
    {
        return strtolower((string) parse_url(self::publicAppUrl(), PHP_URL_HOST));
    }
}
