<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'workos' => [
        'client_id' => env('WORKOS_CLIENT_ID'),
        'secret' => env('WORKOS_API_KEY'),
        'redirect_url' => env('WORKOS_REDIRECT_URL'),
        // Store staff finish signing in on the root domain, not their store's
        // subdomain. Defaults to the staff-sso.callback route when unset.
        'staff_redirect_url' => env('WORKOS_STAFF_REDIRECT_URL'),
    ],

    'platform' => [
        // Where "new store lead" and other platform-level notifications go.
        'admin_email' => env('ADMIN_NOTIFICATION_EMAIL'),

        // The one account that is always approved as a super admin on sign-in,
        // so the platform owner can never be locked out of approving others.
        'super_admin_email' => env('SUPER_ADMIN_EMAIL'),
    ],

    'stripe' => [
        // Platform account keys, one set per mode. Each store takes payments
        // in one mode at a time (stores.stripe_mode), through its own Stripe
        // Connect account for that mode (store_stripe_accounts), with an
        // application fee sent to this platform account.
        //
        // Per mode: the "connected accounts" webhook endpoint's signing secret
        // (store payments), and the "your account" endpoint's (platform
        // subscription billing). Stripe gives each endpoint its own secret;
        // the Stripe CLI's `listen` uses a single secret for both, so leave
        // the platform one unset locally. The test keys fall back to the
        // older unprefixed STRIPE_* names.
        'test' => [
            'key' => env('STRIPE_TEST_PUBLISHABLE_KEY', env('STRIPE_PUBLISHABLE_KEY')),
            'secret' => env('STRIPE_TEST_SECRET_KEY', env('STRIPE_SECRET_KEY')),
            'webhook_secret' => env('STRIPE_TEST_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),
            'platform_webhook_secret' => env('STRIPE_TEST_PLATFORM_WEBHOOK_SECRET', env('STRIPE_PLATFORM_WEBHOOK_SECRET')),
        ],
        'live' => [
            'key' => env('STRIPE_LIVE_PUBLISHABLE_KEY'),
            'secret' => env('STRIPE_LIVE_SECRET_KEY'),
            'webhook_secret' => env('STRIPE_LIVE_WEBHOOK_SECRET'),
            'platform_webhook_secret' => env('STRIPE_LIVE_PLATFORM_WEBHOOK_SECRET'),
        ],
        // The mode funeral homes' monthly platform subscriptions are billed
        // in, whatever mode their store's payments are in: "live" in
        // production and "test" everywhere else, unless set.
        'billing_mode' => env('STRIPE_BILLING_MODE', env('APP_ENV') === 'production' ? 'live' : 'test'),
        'connect_client_id' => env('STRIPE_CONNECT_CLIENT_ID'),
    ],

    // Google Gemini, which drafts memorial stories on the Vital Statistics
    // form. The "write it for me" button only appears once a key is set.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL') ?: 'gemini-2.5-flash',
    ],

];
