<?php

return [
    /*
     * |--------------------------------------------------------------------------
     * | Public pricing (Stripe Payment Links)
     * |--------------------------------------------------------------------------
     * |
     * | Staging defaults match Humano Stripe test mode. Override with .env on
     * | production when you are ready to go live.
     * |
     * | signup_completion (default: payment_link)
     * |   payment_link — Default circuit: after Stripe Payment Link checkout, redirect
     * |     buyers to route('pricing.checkout.complete') with
     * |     ?session_id={CHECKOUT_SESSION_ID} (and optional &category=assistant|business|mentor). User
     * |     and team are ensured, then the user is logged in. Set the same URL in the
     * |     Stripe Payment Link "After payment" redirect field.
     * |   register_first — Opt-in legacy: send visitors to /register before paying
     * |     (set HUMANO_PRICING_SIGNUP_COMPLETION=register_first only if you need this).
     * | Any other or empty env value resolves to payment_link.
     * |
     * | Stripe for this flow: Payment Links for Humano plans always use the platform account
     * | (Cashier / STRIPE_* in .env). Team “own Stripe” settings apply to other products only.
     * |
     */
    'signup_completion' => strtolower(trim((string) env('HUMANO_PRICING_SIGNUP_COMPLETION', 'payment_link'))) === 'register_first'
        ? 'register_first'
        : 'payment_link',

    /*
     * | WhatsApp / inbox AI auto-reply requires an in-effect Assistant plan
     * | (Assistant subscription, including Stripe trial, or the Assistant app trial).
     * | Other Cashier products (hosting, mailer, platform) do not unlock Assistant.
     * | Tests set ASSISTANT_AI_REQUIRES_PLAN=false so existing fixtures keep working.
     */
    'require_paid_plan_for_ai' => filter_var(
        (string) env('ASSISTANT_AI_REQUIRES_PLAN', 'true'),
        FILTER_VALIDATE_BOOLEAN,
    ),

    /*
     * | Per-app trial in hours. Hours <= 0 disables the trial for that catalog.
     * | New teams count from created_at. Teams older than that window (the product
     * | launched after they signed up) start their clock the first time we evaluate
     * | that catalog, so they still get a full trial.
     */
    'app_trials' => [
        'assistant' => (int) env('CMS8_APP_TRIAL_HOURS_ASSISTANT', 48),
        'mailer' => (int) env('CMS8_APP_TRIAL_HOURS_MAILER', 48),
        'platform' => (int) env('CMS8_APP_TRIAL_HOURS_PLATFORM', 0),
        'shop' => (int) env('CMS8_APP_TRIAL_HOURS_SHOP', 48),
        'ads' => (int) env('CMS8_APP_TRIAL_HOURS_ADS', 48),
        'projects' => (int) env('CMS8_APP_TRIAL_HOURS_PROJECTS', 48),
        'affiliates' => (int) env('CMS8_APP_TRIAL_HOURS_AFFILIATES', 0),
        'estimator' => (int) env('CMS8_APP_TRIAL_HOURS_ESTIMATOR', 48),
        'innovation' => (int) env('CMS8_APP_TRIAL_HOURS_INNOVATION', 48),
    ],

    /*
     * | Teams that skip checkout and the app trial (treated as paid). Comma-separated
     * | ids. Default 1,2,3 (internal / early teams). PHPUnit sets this empty so lock
     * | tests stay honest — first factory teams often get those ids.
     */
    'plan_access_team_ids' => array_values(array_unique(array_filter(
        array_map('intval', preg_split('/\s*,\s*/', (string) env('CMS8_PLAN_ACCESS_TEAM_IDS', '1,2,3'), -1, PREG_SPLIT_NO_EMPTY) ?: []),
        static fn (int $id): bool => $id > 0,
    ))),

    /*
     * | Customer token billing on the Assistant subscription period
     * | (calendar month when there is no Stripe period).
     * | The customer sees client_token_multiplier × real tokens (default 10)
     * | priced at OpenRouter list rates. currency is the display / charge
     * | label; USD is converted with exchange_rate_histories (or
     * | exchange_rates) for that month.
     */
    'token_billing' => [
        'base_currency' => 'USD',
        'currency' => env('HUMANO_TOKEN_BILLING_CURRENCY', 'USD'),
        'client_token_multiplier' => (float) env('HUMANO_TOKEN_CLIENT_MULTIPLIER', 10),
        /*
         * | Current team overrides when team_billing_rates has no row.
         * | Changing a value here reprices open usage. Persist history with
         * | TeamBillingRate::setAmount() / php artisan billing:set-team-rate.
         */
        'client_token_multiplier_by_team' => [
            // 1 => 8,
        ],
    ],

    /*
     * | Usage invoice issuance (billing:issue-usage-invoice-drafts).
     * | When auto_charge is false (default), Stripe keeps a draft for manual review.
     * | When true, the draft is finalized and Stripe attempts to charge the
     * | customer's default payment method immediately.
     * |
     * | access_team_ids: complimentary teams that skip usage invoices (same idea
     * | as plan_access_team_ids). Empty = bill every Stripe team. When set
     * | (e.g. 1,2,3,102), those teams are exempt; everyone else is billed.
     */
    'usage_invoices' => [
        'auto_charge' => filter_var(
            env('CMS8_USAGE_INVOICE_AUTO_CHARGE', false),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'access_team_ids' => array_values(array_unique(array_filter(
            array_map('intval', preg_split('/\s*,\s*/', (string) env('CMS8_USAGE_ACCESS_TEAM_IDS', ''), -1, PREG_SPLIT_NO_EMPTY) ?: []),
            static fn (int $id): bool => $id > 0,
        ))),
    ],

    /*
     * | Baileys WhatsApp outbound message billing (USD per sent message).
     * | our_amount is what we charge. reference_amount is the Twilio-like BSP
     * | handling fee used to show savings (Meta Cloud API service replies in
     * | the 24h window are free; BSPs still charge per message).
     */
    'whatsapp_message_billing' => [
        'currency' => env('HUMANO_WHATSAPP_BILLING_CURRENCY', 'USD'),
        // 'currency' => env('HUMANO_WHATSAPP_BILLING_CURRENCY', 'EUR'), // en €
        'our_amount' => (float) env('HUMANO_WHATSAPP_OUR_AMOUNT', 0.008),
        // 'our_amount' => (float) env('HUMANO_WHATSAPP_OUR_AMOUNT', 0.007), // en €
        'reference_amount' => (float) env('HUMANO_WHATSAPP_REFERENCE_AMOUNT', 0.005),
        'our_amount_by_team' => [
            // 1 => 0.002,
        ],
    ],

    /*
     * | Prospect import billing (USD per credit consumed when a prospect is imported).
     * | Every credit used in the usage window is billed from zero, same as email sends.
     */
    'prospect_billing' => [
        'currency' => env('HUMANO_PROSPECT_BILLING_CURRENCY', 'USD'),
        'our_amount' => (float) env('HUMANO_PROSPECT_OUR_AMOUNT', 0.15),
        'our_amount_by_team' => [
            // 1 => 0.10,
        ],
    ],

    /*
     * | Storage billing (USD per MiB occupied now).
     * | Counts media-library files still attached to the team: team files,
     * | multimedia, attachments on contacts, tasks, tickets and communications,
     * | meeting recordings, and transcription audio.
     * | Charged on the open usage cycle and again when that cycle is invoiced.
     */
    'storage_billing' => [
        'currency' => env('HUMANO_STORAGE_BILLING_CURRENCY', 'USD'),
        'our_amount' => (float) env('HUMANO_STORAGE_OUR_AMOUNT', 0.02),
        'our_amount_by_team' => [
            // 1 => 0.05,
        ],
    ],

    /*
     * | Meeting transcription billing (USD per audio minute).
     * | Scribe v2 list price is 0.22 USD per hour, 0.003667 per minute.
     * | The default includes the same ×10 margin as tokens: 0.037 USD per minute.
     * | Charged on audio that finished transcribing, from the first word to the last.
     */
    'transcription_billing' => [
        'currency' => env('HUMANO_TRANSCRIPTION_BILLING_CURRENCY', 'USD'),
        'our_amount' => (float) env('HUMANO_TRANSCRIPTION_OUR_AMOUNT', 0.037),
        'our_amount_by_team' => [
            // 1 => 0.037,
        ],
    ],

    /*
     * | ElevenLabs text-to-speech billing (USD per 1,000 characters).
     * | Multilingual v2 list price is 0.08 USD per 1,000 characters.
     * | The default includes the same ×10 margin as tokens: 0.80 USD.
     * | Charged on the characters sent to the voice, including a reel that fails later.
     */
    'elevenlabs_voice_billing' => [
        'currency' => env('HUMANO_ELEVENLABS_VOICE_BILLING_CURRENCY', 'USD'),
        'our_amount' => (float) env('HUMANO_ELEVENLABS_VOICE_OUR_AMOUNT', 0.8),
        'our_amount_by_team' => [
            // 1 => 0.8,
        ],
    ],

    /*
     * | Paid-ad reel billing (USD per finished video).
     * | Three medium portrait stills at the 0.063 USD list price are 0.189 USD.
     * | The default includes the same ×10 margin as tokens: 1.89 USD.
     * | Charged once the mp4 is stored. The script stays on the token line.
     */
    'paid_ad_video_billing' => [
        'currency' => env('HUMANO_PAID_AD_VIDEO_BILLING_CURRENCY', 'USD'),
        'our_amount' => (float) env('HUMANO_PAID_AD_VIDEO_OUR_AMOUNT', 1.89),
        'our_amount_by_team' => [
            // 1 => 1.89,
        ],
    ],

    /*
     * | Default plan slug when checkout return URL omits &category= (assistant, business, or mentor).
     */
    'post_checkout_plan_slug' => match (strtolower(trim((string) env('HUMANO_PRICING_POST_CHECKOUT_PLAN_SLUG', 'assistant'))))
    {
        'hunter' => 'hunter',
        'business' => 'business',
        'mentor' => 'mentor',
        default => 'assistant',
    },

    /*
     * | Plan slug for the seeded Demo team: {@see TeamDemoSeeder} calls {@see TeamModulesByPricingPlanSyncer}
     * | with this value (assistant, business, or mentor). Mentor = business modules plus enterprise extras below.
     * | Override with HUMANO_PRICING_DEMO_TEAM_PLAN_SLUG.
     */
    'demo_team_plan_slug' => match (strtolower(trim((string) env('HUMANO_PRICING_DEMO_TEAM_PLAN_SLUG', 'business'))))
    {
        'hunter' => 'hunter',
        'business' => 'business',
        'mentor' => 'mentor',
        default => 'assistant',
    },

    /*
     * | Plan slug applied to the personal team created at /register (self-signup).
     * | Uses the same module bundle as {@see plan_team_modules} for that plan (default: hunter).
     * | Override with HUMANO_PRICING_REGISTRATION_TEAM_PLAN_SLUG.
     */
    'registration_team_plan_slug' => match (strtolower(trim((string) env('HUMANO_PRICING_REGISTRATION_TEAM_PLAN_SLUG', 'hunter'))))
    {
        'assistant' => 'assistant',
        'hunter' => 'hunter',
        'business' => 'business',
        'mentor' => 'mentor',
        default => 'hunter',
    },

    /*
     * | Referral / friend promotion code label (e.g. for copy in UI or translations).
     * | Not appended to Payment Link URLs — users enter it in Stripe checkout if they have it.
     */
    'coupon_code' => env('HUMANO_PRICING_COUPON_CODE', 'SOYAMIGO'),

    /*
     * | Promo code shown after slash landing lead capture (/slash). Falls back to coupon_code.
     */
    'slash_lead_coupon_code' => env('SLASH_LANDING_COUPON_CODE', 'HOYMISMO'),

    /*
     * | Payment Link: Checkout custom field keys (lowercase) whose value is the referrer team's Stripe
     * | customer id (cus_…) or legacy numeric referrer enterprise id. Keys must match Stripe's field.
     * | If the custom field is empty, pass client_reference_id=cus_… on the Payment Link URL.
     * | HUMANO_PRICING_PAYMENT_LINK_AFFILIATE_CUSTOM_FIELD_KEYS=referente,affiliate
     */
    'payment_link_affiliate_custom_field_keys' => array_values(array_filter(array_map(
        static fn (string $k): string => strtolower(trim($k)),
        explode(',', (string) env('HUMANO_PRICING_PAYMENT_LINK_AFFILIATE_CUSTOM_FIELD_KEYS', 'referente,affiliate')),
    ))),

    /*
     * | Affiliate commission % on Humano platform billing (team-to-team referrals).
     * | Stored on the referred subscription (subscriptions.referred_by + affiliate_commission_percent).
     * | Applied only when that subscription's invoice is paid, not the team's full account.
     * | Resolution order when stamping a product (sub_) referral:
     * |   1) plan['affiliate_commission_percent'] (optional on each plan)
     * |   2) affiliate_commission_percent_by_catalog[catalog]
     * |   3) this global default (or platform team setting)
     */
    'affiliate_commission_percent' => (float) env('HUMANO_AFFILIATE_COMMISSION_PERCENT', 15),

    /*
     * | Optional per-catalog / subscription-type overrides.
     * | Missing key → global percent above. Hosting shared hosting = 20, VPS = 25.
     */
    'affiliate_commission_percent_by_catalog' => [
        'hosting' => 20,
        'vps' => 25,
    ],

    /*
     * | Agency commission % when the affiliate recommends a Stripe customer (cus_…),
     * | not a single product subscription (sub_…).
     */
    'agency_commission_percent' => (float) env('HUMANO_AGENCY_COMMISSION_PERCENT', 10),

    /*
     * | Team that stores platform-wide affiliate settings (commission %). Defaults to CMS_TEAM_ID.
     */
    'platform_team_id' => (int) env('CMS_TEAM_ID', 0),

    /*
     * | Cookie + session fallback when Stripe checkout omits client_reference_id.
     * | Set on /affiliate/capture and invitation click tracking before redirect.
     */
    'affiliate_referral_cookie_name' => env('HUMANO_AFFILIATE_REFERRAL_COOKIE', 'humano_affiliate_ref'),
    'affiliate_referral_cookie_days' => (int) env('HUMANO_AFFILIATE_REFERRAL_COOKIE_DAYS', 90),

    /*
     * |--------------------------------------------------------------------------
     * | Team modules after checkout (by plan id: assistant, business, mentor)
     * |--------------------------------------------------------------------------
     * |
     * | Matched via stripe_product_id on the subscription vs plans below.
     * | Each plan lists every module key to enable (business repeats assistant + extras,
     * | including mailer, templates, and shop). mentor is business plus org, CRM, API,
     * | files, support, and extended billing keys.
     * | Demo team modules follow demo_team_plan_slug above (default: business).
     * | Keys must match modules.key (see ModuleSeeder). Include settings so team
     * | settings stay usable after paid signup.
     * |
     */
    'plan_team_modules' => [
        'assistant' => [
            'today',
            'settings',
            'calendar',
            'contacts',
            'tasks',
            'prompts',
            'automations',
            'chat',
        ],
        'hunter' => [
            'today',
            'settings',
            'calendar',
            'contacts',
            'tasks',
            'prospecting',
            'prompts',
            'automations',
            'mailer',
            'templates',
            'landings',
            'chat',
            'stores',
            'products',
            'orders',
        ],
        'business' => [
            'settings',
            'dashboard',
            'calendar',
            'clients',
            'contacts',
            'tasks',
            'prospecting',
            'prompts',
            'automations',
            'campaigns',
            'mailer',
            'templates',
            'landings',
            'chat',
            'funnel',
            'invoices',
            'payments',
            'financial',
            'stores',
            'products',
            'orders',
        ],
        'mentor' => [
            'settings',
            'dashboard',
            'calendar',
            'clients',
            'contacts',
            'tasks',
            'prospecting',
            'prompts',
            'automations',
            'campaigns',
            'mailer',
            'landings',
            'chat',
            'funnel',
            'invoices',
            'payments',
            'financial',
            'users',
            'projects',
            'opportunities',
            'templates',
            'integrations',
            'team_files',
            'tickets',
            'departments',
            'collaborators',
            'enterprises',
            'subscriptions',
            'performance_insights',
            'accounting',
            'incomes',
            'expenses',
            'stores',
            'products',
            'orders',
        ],
    ],

    /*
     * |--------------------------------------------------------------------------
     * | Plans (Stripe Payment Links + Price IDs)
     * |--------------------------------------------------------------------------
     * |
     * | Default checkout URLs and Stripe catalog IDs for Humano.app (override with
     * | HUMANO_PRICING_* in .env). Display names and marketing copy live under lang (humano_pricing.php).
     * | Shop / Ads / Projects defaults are Stripe test IDs. Live IDs go in production .env
     * | (see .env.example). Recreate or reuse with `php artisan humano-pricing:publish-stripe`.
     * |
     * | Humano.app Assistant — live defaults (Cashier production is live):
     * |   prod_V8JgY0BNt1q78v, monthly price_1UWNBpRwN51ygFdeqcYBCOrR (54 USD),
     * |   yearly price_1UWNBpRwN51ygFdeHgkwyYVM (540 USD).
     * |   en €: price_1U832rRwN51ygFdeO4vRvsls (49), price_1U832sRwN51ygFdepkVDBeFy (490).
     * |   Test IDs: prod_V8Jgzp5AQyRYmC,
     * |   price_1U832kRwN51ygFdeVvMTtNJH / price_1U832kRwN51ygFdebJxgLunP.
     * | Humano.app Business — …/6oU14nfxjabIbPUbuR43S04, prod_UUoHz602tHBY8b,
     * |   monthly price_1TVoebGelYN536DrLAOm6k90 (299€), yearly price_1TVof6GelYN536DrAaThyVzr (2990€).
     * | Humano.app Mentor — …/4gM4gz3OB0B82fkcyV43S05, prod_UUoIeGCxj2MfcL,
     * |   monthly price_1TVofaGelYN536DrGEL9txGS (999€), yearly price_1TVog3GelYN536DryyMGQ0rE (9990€).
     * |
     * | checkout_available (per plan): when false, the public pricing card hides amounts and shows
     * | "Coming soon" instead of the Stripe subscribe button. Override with HUMANO_PRICING_*_CHECKOUT_AVAILABLE.
     * |
     */
    'plans' => [
        [
            'id' => 'assistant',
            'catalog' => 'assistant',
            'public' => true,
            'checkout_url' => env(
                'HUMANO_PRICING_ASSISTANT_CHECKOUT_URL',
                'https://buy.stripe.com/9B63cxgJsgRw16SaIP1B60f',
            ),
            // 'checkout_url' => env('HUMANO_PRICING_ASSISTANT_CHECKOUT_URL', 'https://buy.stripe.com/5kQ4gzacZ3Nk9HM0Qd43S07'), // en €
            'checkout_url_yearly' => env(
                'HUMANO_PRICING_ASSISTANT_CHECKOUT_URL_YEARLY',
                'https://buy.stripe.com/bJe9AVal48l07vg7wD1B60e',
            ),
            // 'checkout_url_yearly' => env('HUMANO_PRICING_ASSISTANT_CHECKOUT_URL_YEARLY', 'https://buy.stripe.com/aFa5kDgBn5Vs07c56t43S09'), // en €
            'stripe_product_id' => env('HUMANO_PRICING_ASSISTANT_STRIPE_PRODUCT_ID', 'prod_V8JgY0BNt1q78v'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_ASSISTANT_PRICE_MONTHLY_ID', 'price_1UWNBpRwN51ygFdeqcYBCOrR'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_ASSISTANT_PRICE_MONTHLY_ID', 'price_1U832rRwN51ygFdeO4vRvsls'), // en €
            'stripe_price_yearly_id' => env('HUMANO_PRICING_ASSISTANT_PRICE_YEARLY_ID', 'price_1UWNBpRwN51ygFdeHgkwyYVM'),
            // 'stripe_price_yearly_id' => env('HUMANO_PRICING_ASSISTANT_PRICE_YEARLY_ID', 'price_1U832sRwN51ygFdepkVDBeFy'), // en €
            'monthly_amount' => '54',
            // 'monthly_amount' => '49', // en €
            'yearly_amount' => '540',
            // 'yearly_amount' => '490', // en €
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_ASSISTANT_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'hunter',
            'catalog' => 'platform',
            'public' => true,
            'checkout_url' => env(
                'HUMANO_PRICING_HUNTER_CHECKOUT_URL',
                'https://buy.stripe.com/6oU14ngBn2Jg7zE0Qd43S08',
            ),
            'checkout_url_yearly' => env(
                'HUMANO_PRICING_HUNTER_CHECKOUT_URL_YEARLY',
                'https://buy.stripe.com/fZu7sLfxjfw2g6afL743S0a',
            ),
            'stripe_product_id' => env('HUMANO_PRICING_HUNTER_STRIPE_PRODUCT_ID', 'prod_UgXq13WgRU1IiP'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_HUNTER_PRICE_MONTHLY_ID', 'price_1ThAkUGelYN536DrhZmSAwVr'),
            'stripe_price_yearly_id' => env('HUMANO_PRICING_HUNTER_PRICE_YEARLY_ID', 'price_1ThAlmGelYN536Dr7yEl4WaW'),
            'monthly_amount' => env('HUMANO_PRICING_HUNTER_MONTHLY_AMOUNT', '99'),
            'yearly_amount' => env('HUMANO_PRICING_HUNTER_YEARLY_AMOUNT', '990'),
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_HUNTER_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'business',
            'catalog' => 'platform',
            'public' => true,
            'checkout_url' => env(
                'HUMANO_PRICING_BUSINESS_CHECKOUT_URL',
                'https://buy.stripe.com/6oU9AT3OB5VsbPUeH343S06',
            ),
            'checkout_url_yearly' => env(
                'HUMANO_PRICING_BUSINESS_CHECKOUT_URL_YEARLY',
                'https://buy.stripe.com/cNidR998VbfM4ns9mJ43S0b',
            ),
            'stripe_product_id' => env('HUMANO_PRICING_BUSINESS_STRIPE_PRODUCT_ID', 'prod_UUoHz602tHBY8b'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_BUSINESS_PRICE_MONTHLY_ID', 'price_1TVoebGelYN536DrLAOm6k90'),
            'stripe_price_yearly_id' => env('HUMANO_PRICING_BUSINESS_PRICE_YEARLY_ID', 'price_1TVof6GelYN536DrAaThyVzr'),
            'monthly_amount' => '299',
            'yearly_amount' => '2990',
            'popular' => true,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_BUSINESS_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'mentor',
            'catalog' => 'platform',
            'public' => true,
            'checkout_url' => env(
                'HUMANO_PRICING_MENTOR_CHECKOUT_URL',
                'https://buy.stripe.com/4gM4gz3OB0B82fkcyV43S05',
            ),
            'checkout_url_yearly' => env(
                'HUMANO_PRICING_MENTOR_CHECKOUT_URL_YEARLY',
                '',
            ),
            'stripe_product_id' => env('HUMANO_PRICING_MENTOR_STRIPE_PRODUCT_ID', 'prod_UUoIeGCxj2MfcL'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_MENTOR_PRICE_MONTHLY_ID', 'price_1TVofaGelYN536DrGEL9txGS'),
            'stripe_price_yearly_id' => env('HUMANO_PRICING_MENTOR_PRICE_YEARLY_ID', 'price_1TVog3GelYN536DryyMGQ0rE'),
            'monthly_amount' => '999',
            'yearly_amount' => '9990',
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_MENTOR_CHECKOUT_AVAILABLE', 'false'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'innovation',
            'catalog' => 'public',
            'public' => true,
            'checkout_url' => '',
            'external_url' => env('HUMANO_PRICING_INNOVATION_EXTERNAL_URL', 'https://fanyion.com'),
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => '',
            'yearly_amount' => '',
            'popular' => false,
            'checkout_available' => false,
        ],
        [
            'id' => 'mailer_basic',
            'catalog' => 'mailer',
            'public' => false,
            'subscription_type' => 'mailer',
            'checkout_url' => '',
            'checkout_url_yearly' => '',
            'stripe_product_id' => env('HUMANO_PRICING_MAILER_BASIC_STRIPE_PRODUCT_ID', 'prod_TgFjxc4y8IGwPW'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_MAILER_BASIC_PRICE_MONTHLY_ID', 'price_1UWMPeRwN51ygFdeQDA9m6cR'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_MAILER_BASIC_PRICE_MONTHLY_ID', 'price_1SitE6RwN51ygFdeuoV0tTLf'), // en €
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_MAILER_BASIC_MONTHLY_AMOUNT', '17.99'),
            // 'monthly_amount' => env('HUMANO_PRICING_MAILER_BASIC_MONTHLY_AMOUNT', '15.99'), // en €
            'yearly_amount' => '',
            'currency' => 'usd',
            'trial_days' => 30,
            'subscribers_limit' => 3000,
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_MAILER_BASIC_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'mailer_foundation',
            'catalog' => 'mailer',
            'public' => false,
            'subscription_type' => 'mailer',
            'checkout_url' => '',
            'checkout_url_yearly' => '',
            'stripe_product_id' => env('HUMANO_PRICING_MAILER_FOUNDATION_STRIPE_PRODUCT_ID', 'prod_TgFmhp9iYHH3Q4'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_MAILER_FOUNDATION_PRICE_MONTHLY_ID', 'price_1UWMPeRwN51ygFdemVIxQEZK'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_MAILER_FOUNDATION_PRICE_MONTHLY_ID', 'price_1SitGURwN51ygFdeoS4K9YDn'), // en €
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_MAILER_FOUNDATION_MONTHLY_AMOUNT', '39.99'),
            // 'monthly_amount' => env('HUMANO_PRICING_MAILER_FOUNDATION_MONTHLY_AMOUNT', '35.99'), // en €
            'yearly_amount' => '',
            'currency' => 'usd',
            'trial_days' => 30,
            'subscribers_limit' => 20000,
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_MAILER_FOUNDATION_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'mailer_scale',
            'catalog' => 'mailer',
            'public' => false,
            'subscription_type' => 'mailer',
            'checkout_url' => '',
            'checkout_url_yearly' => '',
            'stripe_product_id' => env('HUMANO_PRICING_MAILER_SCALE_STRIPE_PRODUCT_ID', 'prod_TgFmbs3kRkpGxu'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_MAILER_SCALE_PRICE_MONTHLY_ID', 'price_1UWMPfRwN51ygFdeWTLmCKeN'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_MAILER_SCALE_PRICE_MONTHLY_ID', 'price_1SitHHRwN51ygFde3eMKuUtU'), // en €
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_MAILER_SCALE_MONTHLY_AMOUNT', '133.99'),
            // 'monthly_amount' => env('HUMANO_PRICING_MAILER_SCALE_MONTHLY_AMOUNT', '119.99'), // en €
            'yearly_amount' => '',
            'currency' => 'usd',
            'trial_days' => 30,
            'subscribers_limit' => 50000,
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_MAILER_SCALE_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'shop_basic',
            'catalog' => 'shop',
            'public' => false,
            'subscription_type' => 'shop',
            'checkout_url' => env('HUMANO_PRICING_SHOP_BASIC_CHECKOUT_URL', ''),
            'checkout_url_yearly' => env('HUMANO_PRICING_SHOP_BASIC_CHECKOUT_URL_YEARLY', ''),
            'stripe_product_id' => env('HUMANO_PRICING_SHOP_BASIC_STRIPE_PRODUCT_ID', 'prod_V89Ch5pNA8GG1s'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_SHOP_BASIC_PRICE_MONTHLY_ID', 'price_1UWLNLRwN51ygFdeeomEu4Rk'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_SHOP_BASIC_PRICE_MONTHLY_ID', 'price_1U7suBRwN51ygFde4qEpYyXf'), // en €
            'stripe_price_yearly_id' => env('HUMANO_PRICING_SHOP_BASIC_PRICE_YEARLY_ID', 'price_1UWLNLRwN51ygFdeOitvbO0T'),
            // 'stripe_price_yearly_id' => env('HUMANO_PRICING_SHOP_BASIC_PRICE_YEARLY_ID', 'price_1U8cY9RwN51ygFdeLbP98VNT'), // en €
            'monthly_amount' => env('HUMANO_PRICING_SHOP_BASIC_MONTHLY_AMOUNT', '22'),
            // 'monthly_amount' => env('HUMANO_PRICING_SHOP_BASIC_MONTHLY_AMOUNT', '19'), // en €
            'yearly_amount' => env('HUMANO_PRICING_SHOP_BASIC_YEARLY_AMOUNT', '220'),
            // 'yearly_amount' => env('HUMANO_PRICING_SHOP_BASIC_YEARLY_AMOUNT', '190'), // en €
            'currency' => 'usd',
            'trial_days' => 30,
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_SHOP_BASIC_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'shop_premium',
            'catalog' => 'shop',
            'public' => false,
            'subscription_type' => 'shop',
            'checkout_url' => env('HUMANO_PRICING_SHOP_PREMIUM_CHECKOUT_URL', ''),
            'checkout_url_yearly' => env('HUMANO_PRICING_SHOP_PREMIUM_CHECKOUT_URL_YEARLY', ''),
            'stripe_product_id' => env('HUMANO_PRICING_SHOP_PREMIUM_STRIPE_PRODUCT_ID', 'prod_V89CVxlWTlBMe7'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_SHOP_PREMIUM_PRICE_MONTHLY_ID', 'price_1UWLNLRwN51ygFdeexAyzX7u'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_SHOP_PREMIUM_PRICE_MONTHLY_ID', 'price_1U7suDRwN51ygFdeaAni5iw4'), // en €
            'stripe_price_yearly_id' => env('HUMANO_PRICING_SHOP_PREMIUM_PRICE_YEARLY_ID', 'price_1UWLNMRwN51ygFdey43BWmbO'),
            // 'stripe_price_yearly_id' => env('HUMANO_PRICING_SHOP_PREMIUM_PRICE_YEARLY_ID', 'price_1U8cYARwN51ygFdevPvhSfj4'), // en €
            'monthly_amount' => env('HUMANO_PRICING_SHOP_PREMIUM_MONTHLY_AMOUNT', '44'),
            // 'monthly_amount' => env('HUMANO_PRICING_SHOP_PREMIUM_MONTHLY_AMOUNT', '39'), // en €
            'yearly_amount' => env('HUMANO_PRICING_SHOP_PREMIUM_YEARLY_AMOUNT', '440'),
            // 'yearly_amount' => env('HUMANO_PRICING_SHOP_PREMIUM_YEARLY_AMOUNT', '390'), // en €
            'currency' => 'usd',
            'trial_days' => 30,
            'popular' => true,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_SHOP_PREMIUM_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'shop_profesional',
            'catalog' => 'shop',
            'public' => false,
            'subscription_type' => 'shop',
            'checkout_url' => env('HUMANO_PRICING_SHOP_PROFESIONAL_CHECKOUT_URL', ''),
            'checkout_url_yearly' => env('HUMANO_PRICING_SHOP_PROFESIONAL_CHECKOUT_URL_YEARLY', ''),
            'stripe_product_id' => env('HUMANO_PRICING_SHOP_PROFESIONAL_STRIPE_PRODUCT_ID', 'prod_V89C0HW6riezWq'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_SHOP_PROFESIONAL_PRICE_MONTHLY_ID', 'price_1UWLNMRwN51ygFdewePGRwNO'),
            // 'stripe_price_monthly_id' => env('HUMANO_PRICING_SHOP_PROFESIONAL_PRICE_MONTHLY_ID', 'price_1U7suERwN51ygFdefw059YTU'), // en €
            'stripe_price_yearly_id' => env('HUMANO_PRICING_SHOP_PROFESIONAL_PRICE_YEARLY_ID', 'price_1UWLNMRwN51ygFdeDhHtgRAh'),
            // 'stripe_price_yearly_id' => env('HUMANO_PRICING_SHOP_PROFESIONAL_PRICE_YEARLY_ID', 'price_1U8cYBRwN51ygFde7olTT4U0'), // en €
            'monthly_amount' => env('HUMANO_PRICING_SHOP_PROFESIONAL_MONTHLY_AMOUNT', '88'),
            // 'monthly_amount' => env('HUMANO_PRICING_SHOP_PROFESIONAL_MONTHLY_AMOUNT', '79'), // en €
            'yearly_amount' => env('HUMANO_PRICING_SHOP_PROFESIONAL_YEARLY_AMOUNT', '880'),
            // 'yearly_amount' => env('HUMANO_PRICING_SHOP_PROFESIONAL_YEARLY_AMOUNT', '790'), // en €
            'currency' => 'usd',
            'trial_days' => 30,
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_SHOP_PROFESIONAL_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'ads',
            'catalog' => 'ads',
            'public' => false,
            'subscription_type' => 'ads',
            'checkout_url' => env('HUMANO_PRICING_ADS_CHECKOUT_URL', ''),
            'checkout_url_yearly' => env('HUMANO_PRICING_ADS_CHECKOUT_URL_YEARLY', ''),
            'stripe_product_id' => env('HUMANO_PRICING_ADS_STRIPE_PRODUCT_ID', 'prod_V89CoEJptr2nT5'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_ADS_PRICE_MONTHLY_ID', 'price_1U7suFRwN51ygFdeFSm0geeq'),
            'stripe_price_yearly_id' => env('HUMANO_PRICING_ADS_PRICE_YEARLY_ID', 'price_1U8cYBRwN51ygFdeKV6mdxVY'),
            'monthly_amount' => env('HUMANO_PRICING_ADS_MONTHLY_AMOUNT', '49'),
            'yearly_amount' => env('HUMANO_PRICING_ADS_YEARLY_AMOUNT', '490'),
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_ADS_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'projects',
            'catalog' => 'projects',
            'public' => false,
            'subscription_type' => 'projects',
            'checkout_url' => env('HUMANO_PRICING_PROJECTS_CHECKOUT_URL', ''),
            'checkout_url_yearly' => env('HUMANO_PRICING_PROJECTS_CHECKOUT_URL_YEARLY', ''),
            'stripe_product_id' => env('HUMANO_PRICING_PROJECTS_STRIPE_PRODUCT_ID', 'prod_V89Cx8SZW5xrV4'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_PROJECTS_PRICE_MONTHLY_ID', 'price_1U7suGRwN51ygFdeGj0PfgIh'),
            'stripe_price_yearly_id' => env('HUMANO_PRICING_PROJECTS_PRICE_YEARLY_ID', 'price_1U8cYCRwN51ygFdeYjaPphR0'),
            'monthly_amount' => env('HUMANO_PRICING_PROJECTS_MONTHLY_AMOUNT', '29'),
            'yearly_amount' => env('HUMANO_PRICING_PROJECTS_YEARLY_AMOUNT', '290'),
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_PROJECTS_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'affiliates',
            'catalog' => 'affiliates',
            'public' => false,
            'subscription_type' => 'affiliates',
            'checkout_url' => env('HUMANO_PRICING_AFFILIATES_CHECKOUT_URL', ''),
            'checkout_url_yearly' => '',
            'stripe_product_id' => env('HUMANO_PRICING_AFFILIATES_STRIPE_PRODUCT_ID', ''),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_AFFILIATES_PRICE_MONTHLY_ID', ''),
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_AFFILIATES_MONTHLY_AMOUNT', '0'),
            'yearly_amount' => '',
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_AFFILIATES_CHECKOUT_AVAILABLE', 'false'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'estimator',
            'catalog' => 'estimator',
            'public' => false,
            'subscription_type' => 'estimator',
            'checkout_url' => env('HUMANO_PRICING_ESTIMATOR_CHECKOUT_URL', ''),
            'checkout_url_yearly' => '',
            'stripe_product_id' => env('HUMANO_PRICING_ESTIMATOR_STRIPE_PRODUCT_ID', 'prod_VengAbjD6O953p'),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_ESTIMATOR_PRICE_MONTHLY_ID', 'price_1UdU57RwN51ygFde9KwFfUVW'),
            'stripe_price_yearly_id' => env('HUMANO_PRICING_ESTIMATOR_PRICE_YEARLY_ID', 'price_1UdV0qRwN51ygFdesMwcKw6A'),
            'monthly_amount' => env('HUMANO_PRICING_ESTIMATOR_MONTHLY_AMOUNT', '88'),
            'yearly_amount' => env('HUMANO_PRICING_ESTIMATOR_YEARLY_AMOUNT', '880'),
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_ESTIMATOR_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        [
            'id' => 'fanyion',
            'catalog' => 'innovation',
            'public' => false,
            'subscription_type' => 'innovation',
            'checkout_url' => env('HUMANO_PRICING_FANYION_CHECKOUT_URL', ''),
            'checkout_url_yearly' => '',
            'stripe_product_id' => env('HUMANO_PRICING_FANYION_STRIPE_PRODUCT_ID', ''),
            'stripe_price_monthly_id' => env('HUMANO_PRICING_FANYION_PRICE_MONTHLY_ID', ''),
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_FANYION_MONTHLY_AMOUNT', '0'),
            'yearly_amount' => env('HUMANO_PRICING_FANYION_YEARLY_AMOUNT', '0'),
            'popular' => false,
            'checkout_available' => filter_var(
                (string) env('HUMANO_PRICING_FANYION_CHECKOUT_AVAILABLE', 'true'),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        /*
         * | Revision Alpha hosting / VPS / WordPress (affiliate share links).
         * | Landing URLs capture the referrer before redirecting to revisionalpha.com.
         */
        [
            'id' => 'hosting_cloud_starter',
            'catalog' => 'hosting',
            'public' => false,
            'subscription_type' => 'hosting',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_CLOUD_CHECKOUT_URL', 'https://revisionalpha.com/cloud'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_CLOUD_STARTER_MONTHLY_AMOUNT', '22.99'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_cloud_expert',
            'catalog' => 'hosting',
            'public' => false,
            'subscription_type' => 'hosting',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_CLOUD_CHECKOUT_URL', 'https://revisionalpha.com/cloud'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_CLOUD_EXPERT_MONTHLY_AMOUNT', '55.99'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => true,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_cloud_guru',
            'catalog' => 'hosting',
            'public' => false,
            'subscription_type' => 'hosting',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_CLOUD_CHECKOUT_URL', 'https://revisionalpha.com/cloud'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_CLOUD_GURU_MONTHLY_AMOUNT', '114.99'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_vps_value',
            'catalog' => 'vps',
            'public' => false,
            'subscription_type' => 'vps',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_VPS_CHECKOUT_URL', 'https://revisionalpha.com/servidores-dedicados'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_VPS_VALUE_MONTHLY_AMOUNT', '54'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_vps_essential',
            'catalog' => 'vps',
            'public' => false,
            'subscription_type' => 'vps',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_VPS_CHECKOUT_URL', 'https://revisionalpha.com/servidores-dedicados'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_VPS_ESSENTIAL_MONTHLY_AMOUNT', '104'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_vps_comfort',
            'catalog' => 'vps',
            'public' => false,
            'subscription_type' => 'vps',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_VPS_CHECKOUT_URL', 'https://revisionalpha.com/servidores-dedicados'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_VPS_COMFORT_MONTHLY_AMOUNT', '152'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_vps_elite',
            'catalog' => 'vps',
            'public' => false,
            'subscription_type' => 'vps',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_VPS_CHECKOUT_URL', 'https://revisionalpha.com/servidores-dedicados'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_VPS_ELITE_MONTHLY_AMOUNT', '250'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
        [
            'id' => 'hosting_wordpress',
            'catalog' => 'hosting',
            'public' => false,
            'subscription_type' => 'hosting',
            'checkout_url' => env('HUMANO_PRICING_HOSTING_WORDPRESS_CHECKOUT_URL', 'https://revisionalpha.com/wordpress'),
            'checkout_url_yearly' => '',
            'stripe_product_id' => '',
            'stripe_price_monthly_id' => '',
            'stripe_price_yearly_id' => '',
            'monthly_amount' => env('HUMANO_PRICING_HOSTING_WORDPRESS_MONTHLY_AMOUNT', '22.99'),
            'yearly_amount' => '',
            'currency' => 'usd',
            'popular' => false,
            'checkout_available' => true,
        ],
    ],
];
