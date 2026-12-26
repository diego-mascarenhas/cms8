<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PhpReleaseCatalog
{
    /**
     * Latest backported package revisions for PHP branches that no longer receive upstream releases.
     *
     * @var array<string, string>
     */
    private const EOL_PACKAGES = [
        '8.1' => '8.1.34-20',
        '8.0' => '8.0.30-37',
        '7.4' => '7.4.33-43',
        '7.3' => '7.3.33-47',
        '7.2' => '7.2.34-76',
        '7.1' => '7.1.33-91',
        '7.0' => '7.0.33-102',
        '5.6' => '5.6.40-114',
    ];

    /**
     * @param  array{version?: mixed, patch_version?: mixed, package_version?: mixed, status?: mixed}  $php
     */
    public function updateAvailable(array $php): bool
    {
        if (($php['status'] ?? 'installed') !== 'installed')
        {
            return false;
        }

        $branch = is_string($php['version'] ?? null) ? $php['version'] : null;
        if ($branch === null)
        {
            return false;
        }

        $latestPackage = self::EOL_PACKAGES[$branch] ?? null;
        $package = $this->normalizePackage(is_string($php['package_version'] ?? null) ? $php['package_version'] : null);
        if ($latestPackage !== null)
        {
            return $package !== null && version_compare($package, $latestPackage, '<');
        }

        $latestPatch = $this->latestPatch($branch);
        $patch = is_string($php['patch_version'] ?? null) ? $php['patch_version'] : null;
        if (! is_string($latestPatch) || ! is_string($patch) || $patch === '')
        {
            return false;
        }

        return version_compare($patch, $latestPatch, '<');
    }

    public function latestPatch(string $branch): ?string
    {
        if (! preg_match('/^\d+\.\d+$/D', $branch))
        {
            return null;
        }

        $cached = Cache::get($this->cacheKey($branch));
        if (is_string($cached) && $cached !== '')
        {
            return $cached;
        }

        try
        {
            $response = Http::timeout(8)->acceptJson()->get('https://www.php.net/releases/index.php', [
                'json' => 1,
                'max' => 1,
                'version' => $branch,
            ]);
        } catch (ConnectionException)
        {
            return null;
        }

        $releases = $response->json();
        if (! $response->ok() || ! is_array($releases) || $releases === [])
        {
            return null;
        }

        $latest = array_key_first($releases);
        if (! is_string($latest) || ! preg_match('/^\d+\.\d+\.\d+$/D', $latest))
        {
            return null;
        }

        Cache::put($this->cacheKey($branch), $latest, now()->addHours(6));

        return $latest;
    }

    public function packageUpdateAvailable(?string $installed, ?string $candidate): bool
    {
        $installed = $this->normalizePackage($installed);
        $candidate = $this->normalizePackage($candidate);
        if ($installed === null || $candidate === null || $candidate === '(none)')
        {
            return false;
        }

        return version_compare($installed, $candidate, '<');
    }

    public function normalizePackage(?string $package): ?string
    {
        if (! is_string($package) || $package === '' || $package === '(none)')
        {
            return null;
        }

        $package = preg_replace('/^\d+:/', '', $package) ?? $package;
        $package = preg_replace('/\+.*$/', '', $package) ?? $package;

        return $package !== '' ? $package : null;
    }

    private function cacheKey(string $branch): string
    {
        return 'php.latest.'.$branch;
    }
}
