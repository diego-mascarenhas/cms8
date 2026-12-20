<?php

namespace App\Support;

use Illuminate\Http\Request;

class DemoVisitor
{
    public const SESSION_KEY = 'demo_visitor';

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
        if (! $request->hasSession())
        {
            return false;
        }

        return (bool) $request->session()->get(self::SESSION_KEY, false);
    }
}
