<?php

declare(strict_types=1);

use Hypervel\Support\Number;

return [
    /*
    |--------------------------------------------------------------------------
    | Passport Guard
    |--------------------------------------------------------------------------
    |
    | Here you may specify which authentication guard Passport will use when
    | authenticating users. This value should correspond with one of your
    | guards that is already present in your "auth" configuration file.
    | Set this to null to use the current request's default auth guard.
    |
    */

    'guard' => 'web',

    /*
    |--------------------------------------------------------------------------
    | OAuth Routes
    |--------------------------------------------------------------------------
    |
    | Here you may change the path prefix for Passport's routes and specify
    | additional middleware to apply to every OAuth endpoint. Generated
    | authorization and device URLs will use the configured prefix.
    |
    */

    'path' => 'oauth',

    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Pending Authorizations
    |--------------------------------------------------------------------------
    |
    | Each browser session may hold several authorization requests while users
    | log in or review permissions. Requests expire after the given number
    | of seconds. The oldest request is removed when the limit is reached.
    |
    */

    'authorization' => [
        'lifetime' => 600,
        'max_pending' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pushed Authorization Requests
    |--------------------------------------------------------------------------
    |
    | Clients may submit authorization parameters directly and receive a short-
    | lived, single-use reference for the browser. This lifetime is in seconds.
    | Schedule passport:purge to remove unused references after they expire.
    |
    */

    'par' => [
        'lifetime' => (int) env('PASSPORT_PAR_LIFETIME', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Dynamic Client Registration
    |--------------------------------------------------------------------------
    |
    | When dynamic registration is enabled, anonymous clients may request only
    | these scopes. They are also the default when scope is omitted, except
    | for clients using client_credentials, which need explicit scopes.
    | Privileged provisioning requires an access token with the explicit
    | passport:register scope; browser sessions do not qualify.
    |
    */

    'registration' => [
        'scopes' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Proof-Bound Access Tokens
    |--------------------------------------------------------------------------
    |
    | DPoP binds credentials to a client's public key. Proof verification and
    | replay tracking apply only to DPoP requests. Disabling replay tracking
    | permits repeated use of captured proofs during their short lifetime.
    |
    */

    'dpop' => [
        'enabled' => (bool) env('PASSPORT_DPOP_ENABLED', false),
        'replay_protection' => (bool) env('PASSPORT_DPOP_REPLAY_PROTECTION', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Encryption Keys
    |--------------------------------------------------------------------------
    |
    | Passport signs access tokens with an RSA key pair. The "files" store
    | reads local files or the values below. The "database" store keeps
    | encrypted private keys in the database and supports key rotation.
    |
    */

    'key_store' => env('PASSPORT_KEY_STORE', 'files'),

    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'verification_keys' => [],

    /*
    |--------------------------------------------------------------------------
    | Token Pruning
    |--------------------------------------------------------------------------
    |
    | The scheduler purges revoked credentials and tokens that have been
    | expired for the configured number of hours.
    | Without cleanup, old credentials and expired request references accumulate.
    |
    */

    'pruning' => [
        'enabled' => (bool) env('PASSPORT_PRUNING_ENABLED', true),
        'schedule' => env('PASSPORT_PRUNING_SCHEDULE', '53 2 * * *'),
        'hours' => 168,
    ],

    /*
    |--------------------------------------------------------------------------
    | Signing Key Rotation
    |--------------------------------------------------------------------------
    |
    | Database keys are published before they begin signing. The activation
    | delay must exceed the refresh interval so workers load a new public
    | key before tokens use it. Both values are expressed in seconds.
    |
    | With rotation enabled, Passport schedules a daily check for keys that
    | have reached the configured age in days. Your application's scheduler
    | must be running. File keys are managed outside this schedule.
    |
    */

    'key_activation_delay' => (int) env('PASSPORT_KEY_ACTIVATION_DELAY', 86400),

    'key_refresh_interval' => (int) env('PASSPORT_KEY_REFRESH_INTERVAL', 60),

    'key_rotation' => [
        'enabled' => (bool) env('PASSPORT_KEY_ROTATION', true),
        'days' => (int) env('PASSPORT_KEY_ROTATION_DAYS', 90),
        'schedule' => env('PASSPORT_KEY_ROTATION_SCHEDULE', '7 3 * * *'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server Settings
    |--------------------------------------------------------------------------
    |
    | An HTTPS issuer enables discovery, identifies authorization responses
    | and access tokens, and is the audience for JWT client assertions. It
    | cannot contain user information, a query or a fragment. Leave it
    | null for local HTTP development.
    |
    | The server cache size limits how many resolved settings sets each
    | worker retains, including their parsed keys and OAuth servers.
    |
    */

    'issuer' => env('PASSPORT_ISSUER'),

    'server_cache_size' => (int) env('PASSPORT_SERVER_CACHE_SIZE', 1000),

    /*
    |--------------------------------------------------------------------------
    | Assertion and Proof Replay Protection
    |--------------------------------------------------------------------------
    |
    | JWT client assertions and replay-protected DPoP proofs require a shared
    | Redis or database cache store. Null uses the default store. Redis must
    | use noeviction; replay entries must remain until they expire.
    |
    | A database store cannot share an active application transaction. Use a
    | separate cache connection when your application wraps requests in
    | transactions, or choose Redis to avoid a database write per proof.
    |
    */

    'replay' => [
        'store' => env('PASSPORT_REPLAY_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Remote Client Keys
    |--------------------------------------------------------------------------
    |
    | Remote public keys use the store selected below for Passport's cache.
    | The lifetime and minimum refresh interval are expressed in seconds.
    | A new key identifier may trigger an early refresh, at most once per
    | interval, so invalid assertions cannot cause unlimited downloads.
    |
    */

    'client_keys' => [
        'ttl' => Number::tryParseNonNegativeInteger(env('PASSPORT_CLIENT_KEYS_TTL', 3600)),
        'refresh_interval' => Number::tryParseNonNegativeInteger(env('PASSPORT_CLIENT_KEYS_REFRESH_INTERVAL', 60)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Passport Database Connection
    |--------------------------------------------------------------------------
    |
    | By default, Passport's models will utilize your application's default
    | database connection. If you wish to use a different connection you
    | may specify the configured name of the database connection here.
    |
    */

    'connection' => env('PASSPORT_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Token and Client Cache
    |--------------------------------------------------------------------------
    |
    | Caching avoids database lookups when checking access tokens and clients.
    | Use a store shared by every process that changes clients or revokes
    | tokens. Entries expire after the configured number of seconds.
    | A null or omitted store uses your application's default cache store.
    | Omitting "enabled" disables caching, while an omitted TTL or prefix
    | defaults to 300 seconds or "passport".
    |
    */

    'cache' => [
        'enabled' => filter_var(env('PASSPORT_CACHE_ENABLED', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw new InvalidArgumentException('PASSPORT_CACHE_ENABLED must be a boolean.'),
        'store' => env('PASSPORT_CACHE_STORE'),
        'ttl' => Number::tryParseNonNegativeInteger(env('PASSPORT_CACHE_TTL', 300)),
        'prefix' => env('PASSPORT_CACHE_PREFIX', 'passport'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | When hypervel/tenancy is enabled, "clients" selects whether each OAuth
    | client belongs to one tenant ("tenant") or is registered globally and
    | granted access to tenants ("shared"). "servers" selects one authorization
    | server for every tenant ("shared") or a separate server per tenant, which
    | requires the database key store ("tenant").
    |
    */

    'tenancy' => [
        'clients' => env('PASSPORT_TENANCY_CLIENTS', 'tenant'),
        'servers' => env('PASSPORT_TENANCY_SERVERS', 'shared'),
    ],
];
