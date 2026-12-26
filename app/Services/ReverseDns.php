<?php

namespace App\Services;

class ReverseDns
{
    public function lookup(?string $ip): ?string
    {
        if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP))
        {
            return null;
        }

        $host = gethostbyaddr($ip);
        if (! is_string($host) || $host === '' || $host === $ip)
        {
            return null;
        }

        $host = strtolower(rtrim($host, '.'));
        if (! str_contains($host, '.') || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
        {
            return null;
        }

        return $host;
    }
}
