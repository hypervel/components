<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Identity Endpoints
    |--------------------------------------------------------------------------
    |
    | The prefix controls UserInfo and logout; discovery follows Passport's
    | issuer. Middleware applies to every identity route, including discovery.
    | Keep browser-only middleware on the logout browser routes themselves.
    |
    */

    'path' => 'oidc',
    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Identity Tokens and Claims
    |--------------------------------------------------------------------------
    |
    | Token lifetimes are expressed in seconds. Scopes select available profile
    | claims; the user's approval and your current policy control their release.
    |
    */

    'id_token_lifetime' => 300,

    'scope_claims' => [
        'openid' => [],
        'profile' => [
            'name', 'family_name', 'given_name', 'middle_name', 'nickname',
            'preferred_username', 'profile', 'picture', 'website', 'gender',
            'birthdate', 'zoneinfo', 'locale', 'updated_at',
        ],
        'email' => ['email', 'email_verified'],
        'address' => ['address'],
        'phone' => ['phone_number', 'phone_number_verified'],
        'offline_access' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pairwise Subjects
    |--------------------------------------------------------------------------
    |
    | Set a durable, random secret before enabling pairwise clients. Preserve it
    | when moving this issuer. Changing it changes the users' pairwise subjects.
    |
    */

    'pairwise_secret' => env('OIDC_PAIRWISE_SECRET') ?: null,

    /*
    |--------------------------------------------------------------------------
    | Browser Sessions and Logout
    |--------------------------------------------------------------------------
    |
    | Browser participation expires after this many seconds without extending
    | its original lifetime. Use a durable queue for back-channel logout so
    | slow relying parties do not delay the user's request.
    |
    */

    'session_lifetime' => 2592000,
    'logout_connection' => null,
    'logout_queue' => null,

    /*
    |--------------------------------------------------------------------------
    | Expired Client Sessions
    |--------------------------------------------------------------------------
    |
    | Pruning ends expired browser participation and queues logout notifications.
    | If you disable this schedule, run oidc:prune regularly yourself.
    |
    */

    'pruning' => [
        'enabled' => (bool) env('OIDC_PRUNING_ENABLED', true),
        'schedule' => env('OIDC_PRUNING_SCHEDULE', '* * * * *'),
    ],
];
