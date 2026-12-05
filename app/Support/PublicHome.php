<?php

namespace App\Support;

class PublicHome
{
    public static function matches(string $routeName, string $path): bool
    {
        if (config('app.public_home_route') === $routeName)
        {
            return true;
        }

        if (filled(config('app.public_home_route')))
        {
            return false;
        }

        $configured = config('app.public_home_path');

        if (! is_string($configured) || $configured === '')
        {
            return false;
        }

        return '/'.ltrim($configured, '/') === '/'.ltrim($path, '/');
    }
}
