<?php

/**
 * SPA frontends that share cms8 auth (password reset, etc.).
 * Logos should be PNG/JPG under public/ — many clients block SVG in email.
 *
 * @return array{
 *     default: string,
 *     brands: array<string, array{name: string, logo: string, urls: list<string|null>}>
 * }
 */
return [
    'default' => 'assistant',

    'brands' => [
        'assistant' => [
            'name' => 'IDONEO Assistant',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('ASSISTANT_APP_URL', 'https://idoneo-assistant.test'),
                'https://assistant.idoneo.dev',
            ],
        ],
        'wapify' => [
            'name' => 'Wapify',
            'logo' => 'homes/wapify/img/wapifyme-logo-color.png',
            'urls' => [
                env('WAPIFY_APP_URL', 'https://wapify.me'),
                'https://wapify.me',
                'https://www.wapify.me',
            ],
        ],
        'mailer' => [
            'name' => 'IDONEO Mailer',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('MAILER_APP_URL', 'https://idoneo-mailer.test'),
            ],
        ],
        'simplemailer' => [
            'name' => 'SimpleMailer',
            'logo' => 'homes/simplemailer/img/simplemailer-logo-color.png',
            'urls' => [
                env('SIMPLEMAILER_APP_URL', 'https://simplemailer.online'),
                'https://simplemailer.online',
                'https://www.simplemailer.online',
            ],
        ],
        'affiliates' => [
            'name' => 'IDONEO Affiliates',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('AFFILIATES_APP_URL', 'https://idoneo-affiliates.test'),
            ],
        ],
        'ads' => [
            'name' => 'IDONEO Ads',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('ADS_APP_URL', 'https://idoneo-ads.test'),
                env('PAID_ADS_SPA_URL'),
            ],
        ],
        'communications' => [
            'name' => 'IDONEO Communications',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('COMMUNICATIONS_APP_URL', 'https://idoneo-communications.test'),
            ],
        ],
        'shop' => [
            'name' => 'IDONEO Shop',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('SHOP_APP_URL', 'https://shop.idoneo.dev'),
            ],
        ],
        'projects' => [
            'name' => 'IDONEO Projects',
            'logo' => 'assets/img/branding/logo.png',
            'urls' => [
                env('PROJECTS_APP_URL', 'https://idoneo-projects.test'),
            ],
        ],
        'revisionalpha' => [
            'name' => 'Revision Alpha',
            'logo' => 'assets/logo-revision-alpha.png',
            'urls' => [
                env('REVISIONALPHA_APP_URL', 'https://revisionalpha.test'),
            ],
        ],
        'growhit' => [
            'name' => 'Growhit',
            'logo' => 'homes/growhit/img/growhit-logo-color.png',
            'urls' => [
                env('GROWHIT_APP_URL', 'https://growhit.net'),
                env('AXIS_APP_URL'),
                env('PROJECTS_APP_URL'),
                'https://growhit.net',
                'https://www.growhit.net',
                'https://admin.growhit.net',
                'https://play.growhit.net',
                env('GROWHIT_GAME_URL', 'https://play.growhit.net'),
                'http://localhost:3000',
                'http://localhost:3020',
                'http://127.0.0.1:3000',
                'http://127.0.0.1:3020',
            ],
        ],
    ],
];
