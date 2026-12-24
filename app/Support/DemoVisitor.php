<?php

namespace App\Support;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class DemoVisitor
{
    public const SESSION_KEY = 'demo_visitor';

    public const TOKEN_NAME = 'IDONEO Demo Token';

    public const LOCK_MESSAGE = 'Estás en la demo pública de Casa Litoral. Podés recorrer todas las secciones, pero no se pueden crear, editar ni eliminar datos sensibles.';

    public static function start(Request $request): void
    {
        if (! $request->hasSession())
        {
            return;
        }

        $request->session()->put(self::SESSION_KEY, true);
    }

    public static function clear(?Request $request = null): void
    {
        $request ??= request();
        if (! $request->hasSession())
        {
            return;
        }

        $request->session()->forget(self::SESSION_KEY);
    }

    public static function active(?Request $request = null): bool
    {
        $request ??= request();
        if ($request->hasSession() && (bool) $request->session()->get(self::SESSION_KEY, false))
        {
            return true;
        }

        return self::tokenIsDemoVisitor($request);
    }

    private static function tokenIsDemoVisitor(Request $request): bool
    {
        $accessToken = $request->user()?->currentAccessToken();
        if ($accessToken instanceof PersonalAccessToken)
        {
            return $accessToken->name === self::TOKEN_NAME;
        }

        $bearer = $request->bearerToken();
        if (! is_string($bearer) || $bearer === '')
        {
            return false;
        }

        $token = PersonalAccessToken::findToken($bearer);

        return $token !== null && $token->name === self::TOKEN_NAME;
    }
}
