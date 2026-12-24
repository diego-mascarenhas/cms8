<?php

namespace App\Support;

use Illuminate\Http\Request;

class FrontendAppResolver
{
    public const HEADER = 'X-Idoneo-App';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        'growhit' => 'Growhit',
        'legacy' => 'Growhit Legacy',
        'game' => 'Growhit Game',
        'assistant' => 'IDONEO Assistant',
        'ads' => 'IDONEO Ads',
        'mailer' => 'IDONEO Mailer',
        'simplemailer' => 'SimpleMailer',
        'communications' => 'IDONEO Communications',
        'shop' => 'IDONEO Shop',
        'landings' => 'IDONEO Landings',
        'affiliates' => 'IDONEO Affiliates',
        'estimator' => 'IDONEO Estimator',
        'projects' => 'IDONEO Projects',
        'content' => 'IDONEO Content',
        'revisionalpha' => 'Revision Alpha',
        'wapify' => 'Wapify',
        'mobile' => 'App móvil',
        'api' => 'API',
    ];

    public function fromRequest(Request $request): string
    {
        $header = strtolower(trim((string) $request->headers->get(self::HEADER, '')));
        if ($this->isKnown($header))
        {
            return $header;
        }

        foreach ([$request->headers->get('Origin'), $request->headers->get('Referer')] as $url)
        {
            $product = $this->fromUrl(is_string($url) ? $url : null);
            if ($product !== null)
            {
                return $product;
            }
        }

        $tokenName = (string) ($request->user()?->currentAccessToken()?->name ?? '');
        if ($tokenName === 'Revision Alpha Portal')
        {
            return 'revisionalpha';
        }
        if ($tokenName === 'idoneo-mobile')
        {
            return 'mobile';
        }

        return $request->is('api/*') ? 'api' : 'legacy';
    }

    public function label(string $product): string
    {
        return self::LABELS[$product] ?? $product;
    }

    public function isKnown(string $product): bool
    {
        return array_key_exists($product, self::LABELS);
    }

    private function fromUrl(?string $url): ?string
    {
        if ($url === null || $url === '')
        {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT);
        $hostPort = $port ? $host.':'.$port : $host;

        if ($host === '')
        {
            return null;
        }

        foreach ($this->hostMap() as $needle => $product)
        {
            if ($host === $needle || $hostPort === $needle || str_ends_with($host, '.'.$needle))
            {
                return $product;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function hostMap(): array
    {
        $map = [];

        foreach (config('frontend_apps.brands', []) as $product => $brand)
        {
            foreach ($brand['urls'] ?? [] as $url)
            {
                if (! is_string($url) || $url === '')
                {
                    continue;
                }

                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $port = parse_url($url, PHP_URL_PORT);
                if ($host === '')
                {
                    continue;
                }

                $map[$port ? $host.':'.$port : $host] = (string) $product;
            }
        }

        return array_merge($map, [
            'growhit.net' => 'growhit',
            'localhost:3019' => 'growhit',
            '127.0.0.1:3019' => 'growhit',
            'admin.growhit.net' => 'legacy',
            'admin.idoneo.dev' => 'legacy',
            'cms8.test' => 'legacy',
            'play.growhit.net' => 'game',
            'localhost:3020' => 'game',
            '127.0.0.1:3020' => 'game',
            'assistant.idoneo.dev' => 'assistant',
            'idoneo-assistant.test' => 'assistant',
            'idoneo-ads.test' => 'ads',
            'idoneo-mailer.test' => 'mailer',
            'simplemailer.online' => 'simplemailer',
            'idoneo-communications.test' => 'communications',
            'shop.idoneo.dev' => 'shop',
            'idoneo-shop.test' => 'shop',
            'idoneo-landings.test' => 'landings',
            'idoneo-affiliates.test' => 'affiliates',
            'idoneo-estimator.test' => 'estimator',
            'idoneo-projects.test' => 'projects',
            'revisionalpha.test' => 'revisionalpha',
            'wapify.me' => 'wapify',
        ]);
    }
}
