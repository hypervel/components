<?php

declare(strict_types=1);

use Hypervel\Support\Number;

$ttl = env('JWT_TTL', 120);
$refreshTtl = env('JWT_REFRESH_TTL', 20160);

return [
    /*
    |--------------------------------------------------------------------------
    | JWT Driver
    |--------------------------------------------------------------------------
    |
    | The driver used to sign, encode and decode tokens. The "lcobucci"
    | driver is built in. Register other drivers with `Jwt::extend()`;
    | they must implement Hypervel\Jwt\Contracts\ProviderContract.
    |
    */

    'driver' => env('JWT_DRIVER', 'lcobucci'),

    /*
    |--------------------------------------------------------------------------
    | JWT Authentication Secret
    |--------------------------------------------------------------------------
    |
    | Don't forget to set this in your .env file, as it will be used to sign
    | your tokens. You may generate it using the jwt:secret command.
    |
    | Note: This will be used for Symmetric algorithms only (HMAC),
    | since RSA and ECDSA use a private/public key combo (See below).
    |
    */

    'secret' => env('JWT_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | JWT Authentication Keys
    |--------------------------------------------------------------------------
    |
    | The algorithm you are using, will determine whether your tokens are
    | signed with a random string (defined in `JWT_SECRET`) or using the
    | following public & private keys.
    |
    | Symmetric Algorithms:
    | HS256, HS384 & HS512 will use `JWT_SECRET`.
    |
    | Asymmetric Algorithms:
    | RS256, RS384 & RS512 / ES256, ES384 & ES512 will use the keys below.
    |
    */

    'keys' => [
        /*
        |--------------------------------------------------------------------------
        | Public Key
        |--------------------------------------------------------------------------
        |
        | The public key contents or a file:// URI.
        |
        | E.g. 'file://path/to/public/key'
        |
        */

        'public' => env('JWT_PUBLIC_KEY'),

        /*
        |--------------------------------------------------------------------------
        | Private Key
        |--------------------------------------------------------------------------
        |
        | The private key contents or a file:// URI.
        |
        | E.g. 'file://path/to/private/key'
        |
        */

        'private' => env('JWT_PRIVATE_KEY'),

        /*
        |--------------------------------------------------------------------------
        | Passphrase
        |--------------------------------------------------------------------------
        |
        | The passphrase for your private key. Can be null if none set.
        |
        */

        'passphrase' => env('JWT_PASSPHRASE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | JWT time to live
    |--------------------------------------------------------------------------
    |
    | Specify the length of time (in minutes) that the token will be valid for.
    | Defaults to 2 hours.
    |
    | You can also set this to null, to yield a never expiring token.
    | Some people may want this behavior for e.g. a mobile app.
    | This is not particularly recommended, so make sure you have appropriate
    | systems in place to revoke the token if necessary.
    | Notice: If you set this to null, 'exp' must not be listed in 'required_claims'.
    |
    */

    'ttl' => $ttl === null ? null : (Number::tryParseNonNegativeInteger($ttl)
        ?: throw new InvalidArgumentException('JWT_TTL must be positive minutes or null.')),

    /*
    |--------------------------------------------------------------------------
    | Refresh time to live
    |--------------------------------------------------------------------------
    |
    | Specify the length of time (in minutes) that the token can be refreshed
    | within. I.E. The user can refresh their token within a 2 week window of
    | the original token being created until they must re-authenticate.
    | Defaults to 2 weeks.
    |
    | This value also determines how long blacklist entries for refreshable
    | tokens are retained. A null value retains those entries forever.
    |
    | You can also set this to null, to yield an infinite refresh time.
    | Some may want this instead of never expiring tokens for e.g. a mobile app.
    | This is not particularly recommended, so make sure you have appropriate
    | systems in place to revoke the token if necessary.
    |
    */

    'refresh_ttl' => $refreshTtl === null ? null : Number::tryParseNonNegativeInteger($refreshTtl)
        ?? throw new InvalidArgumentException('JWT_REFRESH_TTL must be nonnegative minutes or null.'),

    /*
    |--------------------------------------------------------------------------
    | Issuer
    |--------------------------------------------------------------------------
    |
    | The issuer to add to newly generated tokens.
    |
    */

    'issuer' => env('JWT_ISSUER'),

    /*
    |--------------------------------------------------------------------------
    | JWT hashing algorithm
    |--------------------------------------------------------------------------
    |
    | Specify the hashing algorithm that will be used to sign the token.
    |
    */

    'algo' => env('JWT_ALGO', Hypervel\Jwt\Providers\Provider::ALGO_HS256),

    /*
    |--------------------------------------------------------------------------
    | Validations
    |--------------------------------------------------------------------------
    |
    | Specify the default validations for JWT tokens.
    |
    */
    'validations' => [
        \Hypervel\Jwt\Validations\RequiredClaims::class,
        \Hypervel\Jwt\Validations\ExpiredClaim::class,
        \Hypervel\Jwt\Validations\IssuerClaim::class,
        \Hypervel\Jwt\Validations\IssuedAtClaim::class,
        \Hypervel\Jwt\Validations\NotBeforeClaim::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Required Claims
    |--------------------------------------------------------------------------
    |
    | Specify the required claims that must exist in any token.
    | A TokenInvalidException will be thrown if any of these claims are not
    | present in the payload.
    |
    */

    'required_claims' => [
        // 'iss',
        'iat',
        // 'exp',
        // 'nbf',
        'sub',
        // 'jti',
    ],

    /*
    |--------------------------------------------------------------------------
    | Persistent Claims
    |--------------------------------------------------------------------------
    |
    | Specify the claim keys to keep when a token is refreshed with reset
    | claims. On every refresh, `sub` and `prv` are kept, `nbf`, `exp` and
    | `jti` are rebuilt, and `iat` is kept unless `refresh_iat` is enabled.
    | Without a reset, other claims are kept too.
    |
    | Note: If a claim does not exist then it will be ignored.
    |
    */

    'persistent_claims' => [
        // 'foo',
        // 'bar',
    ],

    /*
    |--------------------------------------------------------------------------
    | Leeway
    |--------------------------------------------------------------------------
    |
    | This property gives the jwt timestamp claims some "leeway".
    | Meaning that if you have any unavoidable slight clock skew on
    | any of your servers then this will afford you some level of cushioning.
    |
    | This applies to the claims `iat`, `nbf` and `exp`, and to the end of
    | the refresh window.
    |
    | Specify in seconds - only if you know you need it.
    |
    */

    'leeway' => Number::tryParseNonNegativeInteger(env('JWT_LEEWAY', 0))
        ?? throw new InvalidArgumentException('JWT_LEEWAY must be nonnegative seconds.'),

    /*
    |--------------------------------------------------------------------------
    | Blacklist Enabled
    |--------------------------------------------------------------------------
    |
    | In order to invalidate tokens, you must have the blacklist enabled.
    | If you do not want or need this functionality, then set this to false.
    |
    */

    'blacklist_enabled' => (bool) env('JWT_BLACKLIST_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Blacklist Cache Store
    |--------------------------------------------------------------------------
    |
    | The cache store used by the default blacklist storage. Use a store that
    | is shared by every server, such as Redis, so revocations apply on all
    | of them. Set it to null to use the default cache store.
    |
    */

    'blacklist_store' => env('JWT_BLACKLIST_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Refresh Issued At
    |--------------------------------------------------------------------------
    |
    | When enabled, refreshed tokens receive a fresh iat claim. When disabled,
    | refreshed tokens keep the original iat claim.
    |
    */

    'refresh_iat' => (bool) env('JWT_REFRESH_IAT', false),

    /*
    |--------------------------------------------------------------------------
    | Subject Locking
    |--------------------------------------------------------------------------
    |
    | When enabled, tokens include a provider model hash to prevent the same
    | subject ID from authenticating against a different provider model.
    |
    */

    'lock_subject' => (bool) env('JWT_LOCK_SUBJECT', true),

    /*
    |--------------------------------------------------------------------------
    | Token Parser
    |--------------------------------------------------------------------------
    |
    | Configure the request input key, cookie name and ordered parser chain
    | used to extract JWT tokens from incoming requests.
    |
    */

    'token' => env('JWT_TOKEN', 'token'),

    'cookie_key_name' => env('JWT_COOKIE_KEY_NAME', 'token'),

    'parser' => [
        \Hypervel\Jwt\Http\Parser\AuthHeaders::class,
    ],

    /*
    | -------------------------------------------------------------------------
    | Blacklist Grace Period
    | -------------------------------------------------------------------------
    |
    | A revoked token remains usable for this many seconds, allowing
    | concurrent requests that use it to finish. Tokens invalidated with
    | `forceForever` are revoked immediately.
    |
    */

    'blacklist_grace_period' => Number::tryParseNonNegativeInteger(env('JWT_BLACKLIST_GRACE_PERIOD', 0))
        ?? throw new InvalidArgumentException('JWT_BLACKLIST_GRACE_PERIOD must be nonnegative seconds.'),

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Specify the various providers used throughout the package. Omitted
    | members use the implementations shown below.
    |
    */

    'providers' => [
        /*
        |--------------------------------------------------------------------------
        | Storage Provider
        |--------------------------------------------------------------------------
        |
        | Specify the provider that is used to store tokens in the blacklist.
        | The default cache storage uses the `blacklist_store` cache store.
        |
        */

        'storage' => Hypervel\Jwt\Storage\CacheStorage::class,
    ],
];
