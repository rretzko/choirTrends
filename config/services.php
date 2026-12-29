<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'api_version' => env('ANTHROPIC_API_VERSION', '2023-06-01'),
        'model' => env('ANTHROPIC_MODEL', 'claude-haiku-4-5-20251001'),
        'repertoire_search_model' => env('ANTHROPIC_REPERTOIRE_SEARCH_MODEL', 'claude-sonnet-5-5'),
        'repertoire_search_effort' => env('ANTHROPIC_REPERTOIRE_SEARCH_EFFORT', 'medium'),
        'song_research_model' => env('ANTHROPIC_SONG_RESEARCH_MODEL', 'claude-sonnet-4-6'),
        'repertoire_search_max_web_searches' => env('ANTHROPIC_REPERTOIRE_SEARCH_MAX_WEB_SEARCHES', 3),
        'biography_model' => env('ANTHROPIC_BIOGRAPHY_MODEL', 'claude-sonnet-5-5'),
        'biography_max_web_searches' => env('ANTHROPIC_BIOGRAPHY_MAX_WEB_SEARCHES', 3),
    ],

    // Outside production the defaults are Cloudflare's "always passes" test keys, for local development.
    // Production has no default: without real keys every check fails (and is logged) instead of passing.
    // https://developers.cloudflare.com/turnstile/troubleshooting/testing/
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY', env('APP_ENV', 'production') === 'production' ? null : '1x00000000000000000000AA'),
        'secret_key' => env('TURNSTILE_SECRET_KEY', env('APP_ENV', 'production') === 'production' ? null : '1x0000000000000000000000000000000AA'),
    ],

    'repertoire_search' => [
        'guest_query_limit' => env('REPERTOIRE_GUEST_QUERY_LIMIT', 5),
        'dashboard_stale_query_limit' => env('REPERTOIRE_DASHBOARD_STALE_QUERY_LIMIT', 5),
        // Cost protection for signed-in users (the Founder is exempt)
        'user_hourly_limit' => env('REPERTOIRE_USER_HOURLY_LIMIT', 10),
        'user_daily_limit' => env('REPERTOIRE_USER_DAILY_LIMIT', 30),
    ],

    // Cost protection for other AI features, per signed-in user
    'ai_limits' => [
        'program_uploads_per_hour' => env('PROGRAM_UPLOADS_PER_HOUR', 10),
        'biography_regenerations_per_day' => env('BIOGRAPHY_REGENERATIONS_PER_DAY', 5),
    ],

];
