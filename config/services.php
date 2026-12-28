<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Stripe, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'forge' => [
        'token' => env('FORGE_API_TOKEN'),
        'organization' => env('FORGE_ORGANIZATION'),
        'ssh_user' => env('FORGE_SSH_USER', 'forge'),
        'ssh_key' => env('FORGE_SSH_KEY'),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'growhit_credits' => [
            // Additional credits => USD cents. More expensive than billed consumption (100 credits = 1 USD).
            'packs' => [
                2000 => 2500,
                4200 => 5000,
                9000 => 10000,
                24000 => 25000,
            ],
            // Free monthly bonus floor in credits (100 credits = 1 USD). Per-team values can only raise it.
            'monthly_free' => (int) env('AI_WALLET_MONTHLY_FREE', 500),
        ],
        'webhook' => [
            'secret' => env('STRIPE_WEBHOOK_SECRET'),
            'tolerance' => env('STRIPE_WEBHOOK_TOLERANCE', 300),
        ],
    ],

    'payment_assignment' => [
        'ai_suggestions' => filter_var(
            env('PAYMENT_ASSIGNMENT_AI_SUGGESTIONS', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
    ],

    'mercadopago' => [
        // When false, skips the scheduled settlement-payer enrich (manual artisan still works).
        'settlement_enrich_schedule_enabled' => filter_var(
            env('MERCADOPAGO_SETTLEMENT_ENRICH_SCHEDULE_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
    ],

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        'from' => env('TWILIO_SMS_FROM'),
        'whatsapp_from' => env('TWILIO_WHATSAPP_FROM'),
        'default_template' => env('TWILIO_DEFAULT_TEMPLATE', 'customer_support'),
    ],

    'notifications' => [
        'email' => env('NOTIFICATION_EMAIL'),
    ],

    'ovh' => [
        'endpoint' => env('OVH_API_ENDPOINT', 'https://eu.api.ovh.com/1.0'),
        'app_key' => env('OVH_APP_KEY'),
        'app_secret' => env('OVH_APP_SECRET'),
        'consumer_key' => env('OVH_CONSUMER_KEY'),
        'enterprise_id' => env('OVH_ENTERPRISE_ID', 1),
    ],

    'porkbun' => [
        'key' => env('PORKBUN_API_KEY'),
        'secret' => env('PORKBUN_SECRET_API_KEY'),
    ],

    'media' => [
        'origin' => env('MEDIA_ORIGIN'),
    ],

    'mailbaby' => [
        'api_key' => env('MAILBABY_API_KEY'),
        'api_url' => env('MAILBABY_API_URL', 'https://api.mailbaby.net'),
        'webhook_secret' => env('MAILBABY_WEBHOOK_SECRET'),
        'enabled' => env('MAILBABY_ENABLED', false),
        'order_id' => env('MAILBABY_ORDER_ID'),
    ],

    'email' => [
        'provider' => env('EMAIL_PROVIDER', 'smtp'), // mailbaby | smtp
        'fallback_to_smtp' => env('EMAIL_FALLBACK_TO_SMTP', true),

        // Email sending delay configuration
        'delay' => [
            'base_minutes' => (int) env('EMAIL_DELAY_BASE_MINUTES', 1), // Minutes between each email
            'random_seconds' => (int) env('EMAIL_DELAY_RANDOM_SECONDS', 60), // Random 0-X seconds added
            'fast_spacing_seconds' => (int) env('EMAIL_FAST_SPACING_SECONDS', 0),
            'cold_spacing_seconds' => (int) env('EMAIL_COLD_SPACING_SECONDS', 30),
            'opening_spacing_seconds' => (int) env('EMAIL_OPENING_SPACING_SECONDS', 60),
            'opening_sends' => (int) env('EMAIL_OPENING_SENDS', 10),
            'max_average_spacing_seconds' => (int) env('EMAIL_MAX_AVERAGE_SPACING_SECONDS', 300),
            'spacing_jitter_ratio' => (float) env('EMAIL_SPACING_JITTER_RATIO', 0.4),
            // Complimentary teams start at 120/hour, lengthen the gap on a bounce, and recover only up to 300/hour.
            // Queue pace is split by history: received, received with an error, never received, and prior error.
            'adaptive_start_seconds' => (int) env('EMAIL_ADAPTIVE_START_SECONDS', 30),
            'adaptive_min_seconds' => (int) env('EMAIL_ADAPTIVE_MIN_SECONDS', 12),
            'adaptive_max_seconds' => (int) env('EMAIL_ADAPTIVE_MAX_SECONDS', 900),
            'confirmed_spacing_seconds' => (int) env('EMAIL_CONFIRMED_SPACING_SECONDS', 12),
            'confirmed_error_spacing_seconds' => (int) env('EMAIL_CONFIRMED_ERROR_SPACING_SECONDS', 20),
            'unconfirmed_spacing_seconds' => (int) env('EMAIL_UNCONFIRMED_SPACING_SECONDS', 20),
            'error_spacing_seconds' => (int) env('EMAIL_ERROR_SPACING_SECONDS', 60),
            'adaptive_bounce_factor' => (int) env('EMAIL_ADAPTIVE_BOUNCE_FACTOR', 2),
            'adaptive_success_factor' => (float) env('EMAIL_ADAPTIVE_SUCCESS_FACTOR', 0.8),
            'adaptive_success_streak' => (int) env('EMAIL_ADAPTIVE_SUCCESS_STREAK', 10),
        ],

        // Campaign processing limits. Basic is 3,000/day, Foundation 20,000 per 12 hours, Scale is a burst.
        'processing' => [
            'deliveries_per_campaign_run' => (int) env('EMAIL_DELIVERIES_PER_CAMPAIGN_RUN', 30),
            'deliveries_per_send_run' => (int) env('EMAIL_DELIVERIES_PER_SEND_RUN', 20),
            'fast_deliveries_per_campaign_run' => (int) env('EMAIL_FAST_DELIVERIES_PER_CAMPAIGN_RUN', 1000),
            'fast_deliveries_per_send_run' => (int) env('EMAIL_FAST_DELIVERIES_PER_SEND_RUN', 1000),
            'resume_schedule_chunk' => (int) env('EMAIL_RESUME_SCHEDULE_CHUNK', 100),
            'spam_probe_seconds' => (int) env('EMAIL_SPAM_PROBE_SECONDS', 3600),
            'spam_probe_queue' => env('EMAIL_SPAM_PROBE_QUEUE', 'track'),
        ],
    ],

    'currencyfreaks' => [
        'api_key' => env('CURRENCYFREAKS_API_KEY'),
        'base_currency' => env('CURRENCYFREAKS_BASE_CURRENCY', 'USD'),
        'target_currencies' => env('CURRENCYFREAKS_TARGET_CURRENCIES', 'ARS,EUR'),
    ],

    'bcra' => [
        'timeout_seconds' => (int) env('BCRA_API_TIMEOUT_SECONDS', 60),
        'connect_timeout_seconds' => (int) env('BCRA_API_CONNECT_TIMEOUT_SECONDS', 30),
        'retries' => (int) env('BCRA_API_RETRIES', 3),
    ],

    'frankfurter' => [
        'base_url' => env('FRANKFURTER_BASE_URL', 'https://api.frankfurter.dev'),
        'timeout_seconds' => (int) env('FRANKFURTER_TIMEOUT_SECONDS', 45),
    ],

    'mcp' => [
        'enabled' => env('MCP_ENABLED', false),
        'endpoint' => env('MCP_ENDPOINT', 'http://localhost:3000/mcp'),
    ],

    'woocommerce' => [
        'url' => env('WOOCOMMERCE_URL'),
        'consumer_key' => env('WOOCOMMERCE_CONSUMER_KEY'),
        'consumer_secret' => env('WOOCOMMERCE_CONSUMER_SECRET'),
    ],

    'google' => [
        'places_api_key' => env('GOOGLE_PLACES_API_KEY', ''),
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        // OAuth callback: {APP_URL}/integrations/google/callback, or full URI via GOOGLE_OAUTH_REDIRECT_URI.
        'redirect' => env(
            'GOOGLE_OAUTH_REDIRECT_URI',
            rtrim((string) config('app.url'), '/').'/integrations/google/callback',
        ),
        'oauth_scopes' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_OAUTH_SCOPES', 'openid,email,profile,https://www.googleapis.com/auth/contacts,https://www.googleapis.com/auth/calendar.events'))))),
    ],

    'webdav' => [
        'base_url' => env('WEBDAV_BASE_URL', 'https://webdav.test'),
        'api_token' => env('WEBDAV_API_TOKEN'),
    ],

    'google_ads' => [
        'client_id' => env('GOOGLE_ADS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_ADS_CLIENT_SECRET'),
        'developer_token' => env('GOOGLE_ADS_DEVELOPER_TOKEN'),
        'login_customer_id' => env('GOOGLE_ADS_LOGIN_CUSTOMER_ID'),
        'redirect' => env('GOOGLE_ADS_REDIRECT_URI', rtrim((string) config('app.url'), '/').'/integrations/ad-platforms/google_ads/callback'),
    ],

    'meta_ads' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'api_version' => env('META_ADS_API_VERSION', 'v21.0'),
        'redirect' => env('META_ADS_REDIRECT_URI', rtrim((string) config('app.url'), '/').'/integrations/ad-platforms/meta/callback'),
    ],

    'linkedin_ads' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        'redirect' => env('LINKEDIN_ADS_REDIRECT_URI', rtrim((string) config('app.url'), '/').'/integrations/ad-platforms/linkedin/callback'),
    ],

    'tiktok_ads' => [
        'app_id' => env('TIKTOK_APP_ID'),
        'app_secret' => env('TIKTOK_APP_SECRET'),
        'redirect' => env('TIKTOK_ADS_REDIRECT_URI', rtrim((string) config('app.url'), '/').'/integrations/ad-platforms/tiktok/callback'),
    ],

    'x_ads' => [
        'enabled' => env('X_ADS_ENABLED', false),
        'client_id' => env('X_ADS_CLIENT_ID'),
        'client_secret' => env('X_ADS_CLIENT_SECRET'),
        'redirect' => env('X_ADS_REDIRECT_URI', rtrim((string) config('app.url'), '/').'/integrations/ad-platforms/x/callback'),
    ],

    'paid_ads' => [
        'spa_url' => env('PAID_ADS_SPA_URL', 'http://localhost:3003'),
    ],

    'assistant' => [
        'url' => env('ASSISTANT_APP_URL', 'https://idoneo-assistant.test'),
    ],

    'mailer' => [
        'url' => env('MAILER_APP_URL', 'https://idoneo-mailer.test'),
    ],

    'communications' => [
        'url' => env('COMMUNICATIONS_APP_URL', 'https://idoneo-communications.test'),
    ],

    'affiliates' => [
        'url' => env('AFFILIATES_APP_URL', 'https://idoneo-affiliates.test'),
    ],

    'ads' => [
        'url' => env('ADS_APP_URL', 'https://idoneo-ads.test'),
    ],

    'projects' => [
        'url' => env('PROJECTS_APP_URL', 'https://idoneo-projects.test'),
    ],

    'shop' => [
        'url' => env('SHOP_APP_URL', 'https://shop.idoneo.dev'),
    ],

    'go' => [
        'url' => env('GO_APP_URL', 'https://go.idoneo.dev'),
        'track_connection' => env('TRACK_QUEUE_CONNECTION', 'redis'),
        'track_queue' => env('TRACK_QUEUE', 'track'),
    ],

    'revisionalpha' => [
        'url' => env('REVISIONALPHA_APP_URL', 'https://revisionalpha.test'),
        'portal_secret' => env('CMS8_PORTAL_SECRET'),
    ],

    'apollo' => [
        'api_key' => env('APOLLO_API_KEY', ''),
    ],

    // Same env names as Mobile: TEAM_TOKEN, API_BASE_URL, LANDING_PROMPT_NAME
    'landing_widget' => [
        'api_url' => env('API_BASE_URL', env('APP_URL', 'https://humano.test')),
        'team_token' => env('TEAM_TOKEN', ''),
        'prompt_name' => env('LANDING_PROMPT_NAME', 'landing'),
        'success_url' => env('LANDING_SUCCESS_URL', ''),
    ],

    'openrouter' => [
        'models_url' => env('OPENROUTER_MODELS_URL', 'https://openrouter.ai/api/v1/models'),
        'cache_seconds' => (int) env('OPENROUTER_MODELS_CACHE_SECONDS', 3600),
        'cache_store' => env('OPENROUTER_MODELS_CACHE_STORE', 'file'),
    ],

    'ffmpeg' => [
        'path' => env('FFMPEG_PATH'),
        'font' => env('FFMPEG_FONT'),
    ],

    'cursor' => [
        'api_key' => env('CURSOR_API_KEY'),
    ],

    'growhit_vision' => [
        'agent_key' => env('GROWHIT_VISION_AGENT_KEY'),
    ],

    'prospect_search' => [
        'team_id' => env('PROSPECT_SEARCH_TEAM_ID'),
        // URL of the Prospection frontend (React app). The email link must point here so users land on the frontend.
        'access_base_url' => env('PROSPECT_ACCESS_BASE_URL'),
        // Stripe Price ID for the export product (one-time payment). Used in subscription page and by the Prospection frontend via API.
        'export_price_id' => env('PROSPECT_EXPORT_STRIPE_PRICE_ID'),
        'export_name' => env('PROSPECT_EXPORT_NAME', 'Prospection'),
        'export_description' => env('PROSPECT_EXPORT_DESCRIPTION', 'Crédito para la búsqueda de prospectos para que puedas transformarlos en clientes.'),
        'export_credits' => (int) env('PROSPECT_EXPORT_CREDITS', 100),
    ],

];
