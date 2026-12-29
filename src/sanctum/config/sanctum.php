<?php

declare(strict_types=1);

use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Sanctum\Http\Middleware\AuthenticateSession;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Support\Number;

return [
    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful_domains' => explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
        Sanctum::currentApplicationUrlWithPort(),
        // Sanctum::currentRequestHost(),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    | Set to null to rely only on each token's expires_at value.
    |
    */

    'expiration' => null,

    /*
    |--------------------------------------------------------------------------
    | Last Used Timestamp
    |--------------------------------------------------------------------------
    |
    | When enabled, Sanctum records the time a personal access token last
    | completed authentication successfully.
    |
    */

    'last_used_at' => (bool) env('SANCTUM_LAST_USED_AT', true),

    /*
    |--------------------------------------------------------------------------
    | Expired Token Pruning
    |--------------------------------------------------------------------------
    |
    | The scheduler removes tokens that have been expired for the configured
    | number of hours. This includes tokens with an individual expiry.
    | Without cleanup, expired tokens remain in the database.
    |
    */

    'pruning' => [
        'enabled' => (bool) env('SANCTUM_PRUNING_ENABLED', true),
        'schedule' => env('SANCTUM_PRUNING_SCHEDULE', '37 1 * * *'),
        'hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. Omitted cookie-encryption and CSRF entries use Sanctum's
    | defaults, while an omitted session authentication entry disables it.
    | Set any entry to null to remove that middleware from the pipeline.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => PreventRequestForgery::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Token Caching
    |--------------------------------------------------------------------------
    |
    | When enabled, Sanctum will cache token and tokenable lookups to improve
    | performance. The last_used_at timestamp will be updated at the specified
    | interval instead of on every request to reduce database writes. The TTL
    | is the maximum time a cached tokenable identity may remain stale. A
    | null store uses the default cache store. The cache record may be omitted
    | to disable caching. Its other members default to the values shown below.
    | The update interval accepts zero to write after every authentication.
    |
    */

    'cache' => [
        'enabled' => filter_var(env('SANCTUM_CACHE_ENABLED', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw new InvalidArgumentException('SANCTUM_CACHE_ENABLED must be a boolean.'),
        'store' => env('SANCTUM_CACHE_STORE'),
        'ttl' => Number::tryParseNonNegativeInteger(env('SANCTUM_CACHE_TTL', 300)),
        'prefix' => env('SANCTUM_CACHE_PREFIX', 'sanctum'),
        'last_used_at_update_interval' => Number::tryParseNonNegativeInteger(
            env('SANCTUM_LAST_USED_AT_UPDATE_INTERVAL', 300),
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Disable route registration when the application provides its own CSRF
    | cookie endpoint. The prefix applies to Sanctum's built-in route.
    |
    */

    'routes' => true,

    'prefix' => 'sanctum',
];
