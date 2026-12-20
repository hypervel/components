<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Relying Party ID
    |--------------------------------------------------------------------------
    |
    | The relying party ID represents your application in the WebAuthn protocol.
    | This is typically your domain (e.g., "example.com"). Passkeys are bound
    | to this ID and can only be verified on matching domains. When null,
    | Passkeys falls back to the host parsed from `app.url` (or the current
    | tenant domain when Tenancy is enabled).
    |
    */

    'relying_party_id' => env('PASSKEYS_RELYING_PARTY_ID'),

    /*
    |--------------------------------------------------------------------------
    | Allowed Origins
    |--------------------------------------------------------------------------
    |
    | The origins permitted to complete WebAuthn ceremonies. Passkeys bound
    | to the relying party ID above will only verify when the browser
    | reports one of these origins. When null, Passkeys falls back to
    | `app.url` (or the current tenant origin when Tenancy is enabled).
    |
    | To override this list, pass a callback to Passkeys::allowedOriginsUsing()
    | that returns an array or collection of trusted origin strings.
    |
    */

    'allowed_origins' => env('PASSKEYS_ALLOWED_ORIGINS') === null
        ? null
        : env_array('PASSKEYS_ALLOWED_ORIGINS'),

    /*
    |--------------------------------------------------------------------------
    | User Handle Secret
    |--------------------------------------------------------------------------
    |
    | A nonempty secret used to derive a stable WebAuthn user handle from each
    | user model. Set this explicitly if you rotate your application key.
    | When both values are null, Passkeys reports the missing secret when used.
    |
    */

    'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config()->nullableString('app.key')),

    /*
    |--------------------------------------------------------------------------
    | WebAuthn Timeout
    |--------------------------------------------------------------------------
    |
    | The timeout in milliseconds for WebAuthn operations. This determines
    | how long users have to complete passkey registration or verification.
    |
    */

    'timeout' => (int) env('PASSKEYS_TIMEOUT', 60_000),

    /*
    |--------------------------------------------------------------------------
    | Passkeys Guard
    |--------------------------------------------------------------------------
    |
    | The authentication guard used by the standalone Passkeys routes. When this
    | value is null, Passkeys uses the current request guard.
    |
    */

    'guard' => null,

    /*
    |--------------------------------------------------------------------------
    | Passkeys Routes Middleware
    |--------------------------------------------------------------------------
    |
    | Here you may specify which middleware Passkeys will assign to the routes
    | that it registers with the application. If necessary, you may change
    | these middleware but typically this provided default is preferred.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Passkeys Management Middleware
    |--------------------------------------------------------------------------
    |
    | Here you may specify the middleware applied to passkey management routes
    | that create or delete passkeys. By default, Hypervel's password
    | confirmation middleware is used.
    |
    */

    'management_middleware' => ['password.confirm'],

    /*
    |--------------------------------------------------------------------------
    | Passkeys Throttling
    |--------------------------------------------------------------------------
    |
    | Middleware used to throttle passkey endpoints. Set to null to disable.
    |
    */

    'throttle' => 'throttle:6,1',
];
