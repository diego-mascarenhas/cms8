<?php

namespace App\Support;

use Carbon\Carbon;

class NotificationMessageText
{
    /**
     * @var list<string>
     */
    private const HIDDEN_KEYS = [
        'hash',
        'password',
        'token',
        'secret',
        'api_key',
    ];

    /**
     * @var array<string, string>
     */
    private const LABELS = [
        'id' => 'ID',
        'empresa' => 'Empresa',
        'id_contacto' => 'Contacto',
        'username' => 'Usuario',
        'tipo' => 'Tipo',
        'total_neto' => 'Total neto',
        'saldo' => 'Saldo',
        'id_forma_pago' => 'Forma de pago',
        'simbolo' => 'Símbolo',
        'fecha' => 'Fecha',
        'vencimiento' => 'Vencimiento',
        'comprobante' => 'Comprobante',
        'link' => 'Enlace',
        'id_empresa' => 'Empresa',
        'id_cuenta' => 'Cuenta',
        'nombre' => 'Nombre',
    ];

    public static function plain(?string $message): string
    {
        $message = trim(strip_tags((string) $message));

        if ($message === '')
        {
            return '';
        }

        $decoded = self::decodeJson($message);

        if ($decoded === null)
        {
            return $message;
        }

        $lines = self::linesFromValue($decoded);

        return $lines === [] ? $message : implode("\n", $lines);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private static function decodeJson(string $message): ?array
    {
        $first = $message[0] ?? '';

        if ($first !== '{' && $first !== '[')
        {
            return null;
        }

        $decoded = json_decode($message, true);

        if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE)
        {
            return null;
        }

        return $decoded;
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return list<string>
     */
    private static function linesFromValue(array $value, string $prefix = ''): array
    {
        $lines = [];
        $isList = array_is_list($value);

        foreach ($value as $key => $item)
        {
            $keyName = $isList ? (string) ((int) $key + 1) : (string) $key;

            if (! $isList && self::isHiddenKey($keyName))
            {
                continue;
            }

            $label = $prefix === ''
                ? self::labelFor($keyName)
                : $prefix.' '.self::labelFor($keyName);

            if (is_array($item))
            {
                $lines = array_merge($lines, self::linesFromValue($item, $label));

                continue;
            }

            if ($item === null || $item === '')
            {
                continue;
            }

            if (is_bool($item))
            {
                $item = $item ? 'sí' : 'no';
            }

            $lines[] = $label.': '.self::formatScalar($keyName, (string) $item);
        }

        return $lines;
    }

    private static function isHiddenKey(string $key): bool
    {
        return in_array(strtolower($key), self::HIDDEN_KEYS, true);
    }

    private static function labelFor(string $key): string
    {
        if (isset(self::LABELS[$key]))
        {
            return self::LABELS[$key];
        }

        return ucfirst(str_replace('_', ' ', $key));
    }

    private static function formatScalar(string $key, string $value): string
    {
        if (self::looksLikeUnixTimestamp($key, $value))
        {
            return Carbon::createFromTimestamp((int) $value)->format('d/m/Y');
        }

        return $value;
    }

    private static function looksLikeUnixTimestamp(string $key, string $value): bool
    {
        if (preg_match('/^\d{9,11}$/', $value) !== 1)
        {
            return false;
        }

        $normalized = strtolower($key);

        return str_contains($normalized, 'fecha')
            || str_contains($normalized, 'vencimiento')
            || str_contains($normalized, 'date')
            || str_contains($normalized, 'timestamp');
    }
}
