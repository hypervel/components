<?php

declare(strict_types=1);

use Hypervel\Fortify\Features;

return [
    'middleware' => ['web'],
    'guard' => null,
    'auth_middleware' => 'auth',
    'username' => 'email',
    'email' => 'email',
    'views' => true,
    'prefix' => '',
    'domain' => null,
    'lowercase_usernames' => false,

    /*
    |--------------------------------------------------------------------------
    | Rate Limiters
    |--------------------------------------------------------------------------
    |
    | Email verification and password confirmation are always rate limited.
    | Two-factor challenges use Fortify's account-scoped limiter by default.
    | Other limiters may be null.
    |
    */

    'limiters' => [
        'login' => null,
        'two-factor' => 'two-factor',
        'passkeys' => null,
        'verification' => 'fortify.verification',
        'confirm-password' => 'fortify.confirm-password',
    ],
    'paths' => [
        'login' => null,
        'logout' => null,
        'password' => [
            'request' => null,
            'reset' => null, // The reset token belongs in the query string. Omit {token} from the path.
            'email' => null,
            'update' => null,
            'confirm' => null,
            'confirmation' => null,
        ],
        'register' => null,
        'verification' => [
            'notice' => null,
            'verify' => null,
            'send' => null,
        ],
        'user-profile-information' => [
            'update' => null,
        ],
        'user-password' => [
            'update' => null,
        ],
        'two-factor' => [
            'login' => null,
            'enable' => null,
            'confirm' => null,
            'disable' => null,
            'qr-code' => null,
            'secret-key' => null,
            'recovery-codes' => null,
        ],
        'passkey' => [
            'login-options' => null,
            'login' => null,
            'confirm-options' => null,
            'confirm' => null,
            'registration-options' => null,
            'store' => null,
            'destroy' => null,
        ],
    ],
    'redirects' => [
        'login' => null,
        'logout' => null,
        'password-confirmation' => null,
        'register' => null,
        'email-verification' => null,
        'password-reset' => null,
    ],
    /*
    |--------------------------------------------------------------------------
    | Passkeys
    |--------------------------------------------------------------------------
    |
    | These settings connect Fortify to Hypervel's passkey support. When
    | relying_party_id or allowed_origins is null, Passkeys falls back to
    | explicit passkeys.* configuration, Tenancy domain resolution, or app.url.
    |
    */

    'passkeys' => [
        'relying_party_id' => env('PASSKEYS_RELYING_PARTY_ID'),
        'allowed_origins' => env('PASSKEYS_ALLOWED_ORIGINS') === null
            ? null
            : env_array('PASSKEYS_ALLOWED_ORIGINS'),
        'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config()->nullableString('app.key')),
        'timeout' => (int) env('PASSKEYS_TIMEOUT', 60_000),
    ],
    'features' => [
        Features::registration(),
        Features::resetPasswords(),
        Features::emailVerification(),
        Features::updateProfileInformation(),
        Features::updatePasswords(),
        Features::twoFactorAuthentication(),
        Features::passkeys(),
    ],
];
