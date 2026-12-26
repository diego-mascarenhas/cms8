<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;

class ForgeRebootCheck
{
    /**
     * @return array{reboot_required: bool|null, php_packages: list<array{version: string, installed: string|null, candidate: string|null}>}
     */
    public function inspect(?string $ip, int $port = 22): array
    {
        $unknown = ['reboot_required' => null, 'php_packages' => []];
        if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP) || $port < 1 || $port > 65535)
        {
            return $unknown;
        }

        $user = config('services.forge.ssh_user');
        if (! is_string($user) || $user === '')
        {
            $user = 'forge';
        }
        if (! preg_match('/^[a-z_][a-z0-9_-]*$/D', $user))
        {
            return $unknown;
        }

        $command = [
            'ssh',
            '-o', 'BatchMode=yes',
            '-o', 'ConnectTimeout=5',
            '-o', 'StrictHostKeyChecking=accept-new',
            '-p', (string) $port,
        ];
        $key = config('services.forge.ssh_key');
        if (is_string($key) && $key !== '' && is_readable($key))
        {
            $command[] = '-o';
            $command[] = 'IdentitiesOnly=yes';
            $command[] = '-i';
            $command[] = $key;
        }
        $command[] = $user.'@'.$ip;
        $command[] = $this->remoteScript();

        $result = Process::timeout(12)->run($command);
        if (! $result->successful())
        {
            return $unknown;
        }

        return $this->parse($result->output());
    }

    private function remoteScript(): string
    {
        return 'if [ -f /var/run/reboot-required ]; then echo reboot:1; else echo reboot:0; fi; '
            .'for dir in /etc/php/*; do '
            .'v=${dir##*/}; '
            .'inst=$(dpkg-query -W -f=\'${Version}\' "php${v}-cli" 2>/dev/null || true); '
            .'cand=$(apt-cache policy "php${v}-cli" 2>/dev/null | awk \'/Candidate:/ {print $2}\'); '
            .'echo "php:${v}:${inst}:${cand}"; '
            .'done';
    }

    /**
     * @return array{reboot_required: bool|null, php_packages: list<array{version: string, installed: string|null, candidate: string|null}>}
     */
    private function parse(string $output): array
    {
        $reboot = null;
        $packages = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line)
        {
            $line = trim($line);
            if ($line === 'reboot:1')
            {
                $reboot = true;
            } elseif ($line === 'reboot:0')
            {
                $reboot = false;
            } elseif (preg_match('/^php:(\d+\.\d+):([^:]*):([^:]*)$/D', $line, $matches) === 1)
            {
                $packages[] = [
                    'version' => $matches[1],
                    'installed' => $matches[2] !== '' ? $matches[2] : null,
                    'candidate' => $matches[3] !== '' ? $matches[3] : null,
                ];
            }
        }

        return ['reboot_required' => $reboot, 'php_packages' => $packages];
    }
}
