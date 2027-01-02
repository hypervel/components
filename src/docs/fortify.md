# Hypervel Fortify

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
    - [Features](#features)
    - [Views](#views)
    - [Routes](#routes)
    - [Redirects](#redirects)
    - [Multi-Guard Applications](#multi-guard-applications)
- [Authentication](#authentication)
    - [Customizing User Authentication](#customizing-user-authentication)
    - [Customizing the Login Pipeline](#customizing-the-login-pipeline)
    - [Rate Limiting](#rate-limiting)
- [Registration](#registration)
- [Password Resets](#password-resets)
- [Email Verification](#email-verification)
- [Profile Information](#profile-information)
- [Passwords](#passwords)
- [Password Confirmation](#password-confirmation)
- [Two-Factor Authentication](#two-factor-authentication)
- [Passkeys](#passkeys)
    - [Enabling Passkeys](#enabling-passkeys)
    - [JavaScript Client](#passkeys-javascript-client)
    - [Authenticating With Passkeys](#authenticating-with-passkeys)
    - [Confirming Password With Passkeys](#confirming-password-with-passkeys)
    - [Registering Passkeys](#registering-passkeys)
    - [Deleting Passkeys](#deleting-passkeys)
    - [Customizing Passkeys](#customizing-passkeys)
    - [Passkey Models](#passkey-models)
    - [Authenticator Icons](#authenticator-icons)
    - [Passkey Cleanup](#passkey-cleanup)
    - [Standalone Passkeys](#standalone-passkeys)
- [Swoole And Worker State](#swoole-and-worker-state)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Hypervel Fortify is a headless authentication backend for Hypervel applications. Fortify registers the routes, controllers, actions, response contracts, and feature flags needed for common authentication workflows:

<div class="content-list" markdown="1">

- Login and logout.
- Registration.
- Password reset links and password resets.
- Email verification.
- Profile information updates.
- Password updates.
- Password confirmation.
- Two-factor authentication.
- Passkey authentication through `hypervel/passkeys`.

</div>

Fortify does not provide a frontend. You may render traditional Hypervel views, build your own SPA, or use Fortify as a JSON backend. Applications customize behavior by publishing Fortify's action classes and by binding or configuring response contracts.

The passkey implementation lives in the separate `hypervel/passkeys` package. Fortify integrates with it and exposes passkeys as a Fortify feature, while the passkeys package remains usable for custom authentication flows outside Fortify.

<a name="installation"></a>
## Installation

Install Fortify with Composer:

```shell
composer require hypervel/fortify
```

Then run the install command:

```shell
php artisan fortify:install
```

The command publishes Fortify's configuration, action classes, service provider, and migrations. After publishing, run your migrations:

```shell
php artisan migrate
```

Fortify's package service provider is discovered automatically. The install command also registers the published `App\Providers\FortifyServiceProvider` in `bootstrap/providers.php`; that provider is where application-specific Fortify callbacks and action bindings should be configured.

<a name="configuration"></a>
## Configuration

Fortify's configuration file is published to `config/fortify.php`.

By default, `fortify.guard` is `null` and Fortify uses Hypervel's current default guard for the request. A standard application uses `auth.defaults.guard`; a multi-guard application may select the guard early in middleware by calling `Auth::shouldUse($guard)`. If `fortify.guard` is set, Fortify adds guard-selection middleware to its built-in route group before `guest`, `auth`, and `password.confirm`, so the configured guard becomes the current request guard for all Fortify routes.

When Fortify owns passkey routes, those integrated routes use `fortify.guard`. The standalone `passkeys.guard` setting only matters when using the Passkeys package without Fortify.

Password reset broker selection follows the selected guard. Guards that send password reset links declare their broker with the `passwords` key in `config/auth.php`.

<a name="features"></a>
### Features

Fortify features are enabled in the `features` array:

```php
use Hypervel\Fortify\Features;

'features' => [
    Features::registration(),
    Features::resetPasswords(),
    // Features::emailVerification(),
    Features::updateProfileInformation(),
    Features::updatePasswords(),
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
        'secret-length' => 32,
        // 'window' => 0,
    ]),
    Features::passkeys([
        'confirmPassword' => true,
    ]),
],
```

Email verification is commented out in newly published configuration. Enable it after your user model implements the [`MustVerifyEmail` contract](/docs/{{version}}/fortify#email-verification).

Supplying options to `Features::twoFactorAuthentication()` or `Features::passkeys()` stores them in the process-global config repository and should only be done during boot. Calling either method without options only returns its feature identifier and is safe during request handling.

<a name="views"></a>
### Views

Fortify does not ship frontend views, but view routes are enabled by default. If `fortify.views` is `true`, Fortify registers view routes for login, registration, password reset, email verification, password confirmation, and two-factor challenge pages. Register view responses with the methods below, or set `fortify.views` to `false` when your application only uses JSON endpoints.

Keep `{token}` out of `fortify.paths.password.reset`. Read `$request->query('token')` in the reset view and submit it in a hidden field. A missing, blank or non-string query token returns 404.

If views are disabled while password resets remain enabled, define a [`password.reset` route](/docs/{{version}}/passwords#the-password-reset-form) or [customize the password reset URL](/docs/{{version}}/passwords#reset-link-customization) during boot with `ResetPassword::createUrlUsing()`.

Register view responses during boot:

```php
use Hypervel\Fortify\Fortify;

public function boot(): void
{
    Fortify::loginView('auth.login');
    Fortify::registerView('auth.register');
    Fortify::requestPasswordResetLinkView('auth.forgot-password');
    Fortify::resetPasswordView('auth.reset-password');
    Fortify::verifyEmailView('auth.verify-email');
    Fortify::confirmPasswordView('auth.confirm-password');
    Fortify::twoFactorChallengeView('auth.two-factor-challenge');
}
```

These methods mutate worker-lifetime bindings and should be called only during application boot or tests.

<a name="routes"></a>
### Routes

Fortify registers its routes automatically unless `Fortify::ignoreRoutes()` is called during boot. Route paths may be customized through `fortify.paths`.

When `fortify.guard` is `null`, Fortify uses bare `guest`, `auth`, and `password.confirm` middleware in its built-in routes. This is intentional: those middleware use the current request default guard selected by your application. When `fortify.guard` is set, Fortify first runs `auth.guard:{guard}` so the configured guard becomes the current request guard before those middleware run.

For full control, disable Fortify's route registration and register routes yourself:

```php
use Hypervel\Fortify\Fortify;

public function register(): void
{
    Fortify::ignoreRoutes();
}
```

<a name="redirects"></a>
### Redirects

Fortify uses the [shared signed-in destination](/docs/{{version}}/authentication#redirecting-authenticated-users) after login, registration, password confirmation and email verification. A saved intended URL takes priority. Set a path in `fortify.redirects` to customize an individual action, such as sending newly registered users to onboarding.

Redirects may also be computed per request:

```php
use Hypervel\Fortify\Fortify;
use Hypervel\Http\Request;

public function boot(): void
{
    Fortify::redirectUsing('login', function (Request $request): string {
        return $request->user()?->isAdmin() ? '/dashboard' : '/account';
    });
}
```

The callback is registered for the worker lifetime, but the callback result is computed for each request. This is safe for multi-tenant and multi-guard applications as long as you do not cache request-specific data in static properties.

A non-empty destination returned by the action callback takes precedence over its configured path. After a password reset, Fortify uses the shared login destination when views are enabled and a login destination exists, otherwise the signed-in destination. Logout defaults to `/`. Both actions accept their own redirect overrides.

Standalone Passkeys uses the same signed-in destination. Use `Passkeys::redirectUsing()` to customize passkey login specifically. When Fortify integrates passkeys, its login redirect applies to both password and passkey login.

<a name="multi-guard-applications"></a>
### Multi-Guard Applications

With the default `fortify.guard` value of `null`, Fortify uses the current request default guard. For domain-based, path-based, tenant-based, or role-based guard selection, add middleware early in the stack:

```php
'guards' => [
    'web' => [
        'driver' => 'session',
        'provider' => 'users',
        'passwords' => 'users',
    ],

    'admin' => [
        'driver' => 'session',
        'provider' => 'admins',
        'passwords' => 'admins',
    ],
],
```

```php
use Closure;
use Hypervel\Contracts\Auth\Factory as Auth;
use Hypervel\Http\Request;

final class SelectAuthenticationGuard
{
    public function __construct(
        private readonly Auth $auth,
    ) {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $this->auth->shouldUse($request->routeIs('admin.*') ? 'admin' : 'web');

        return $next($request);
    }
}
```

Run this middleware before `guest`, `auth`, `password.confirm`, Fortify controllers, and Passkeys controllers. Named middleware select their guard as the request default: `auth:admin` selects `admin` when authentication succeeds, and `guest:admin` selects `admin` when the request passes the guest check. Use middleware like the example above when many routes should share one guard without naming it on each middleware.

If every built-in Fortify route should use the same guard, set `fortify.guard` instead of writing custom middleware. Fortify will apply that guard to its own routes and to integrated passkey routes. When using `hypervel/passkeys` without Fortify, use the standalone `passkeys.guard` setting the same way.

Registration remains application-controlled. Multi-guard applications should make the published `CreateNewUser` action aware of the selected guard, route, tenant, or domain and create the correct user model there.

<a name="authentication"></a>
## Authentication

Fortify's login route accepts the field configured by `fortify.username` and a `password` field. The default username field is `email`. A `remember` field may be provided to use remember-me authentication.

The published Fortify configuration lowercases usernames and email addresses during login, registration, profile updates, password reset link requests, and password resets. Set `fortify.lowercase_usernames` to `false` to disable this behavior. Applications without a published `config/fortify.php` file use the package fallback of `false`.

<a name="customizing-user-authentication"></a>
### Customizing User Authentication

Use `Fortify::authenticateUsing()` when your application needs custom credential validation:

```php
use App\Models\User;
use Hypervel\Fortify\Fortify;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Hash;

public function boot(): void
{
    Fortify::authenticateUsing(function (Request $request): ?User {
        $email = $request->input('email');
        $password = $request->input('password');

        if (! is_string($email) || ! is_string($password)) {
            return null;
        }

        $user = User::where('email', $email)->first();

        return $user !== null && is_string($user->password) && Hash::check($password, $user->password)
            ? $user
            : null;
    });
}
```

Register this callback during boot. The callback persists for the worker lifetime.

<a name="customizing-the-login-pipeline"></a>
### Customizing the Login Pipeline

Fortify authenticates requests through a pipeline. You may replace the default pipeline:

```php
use Hypervel\Fortify\Actions\AttemptToAuthenticate;
use Hypervel\Fortify\Actions\PrepareAuthenticatedSession;
use Hypervel\Fortify\Fortify;
use Hypervel\Http\Request;

public function boot(): void
{
    Fortify::authenticateThrough(function (Request $request): array {
        return [
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
        ];
    });
}
```

<a name="rate-limiting"></a>
### Rate Limiting

The package defaults leave `fortify.limiters.login` and `fortify.limiters.passkeys` unset. Login requests then use Fortify's login throttling pipeline, and passkey routes are not throttled unless configured. The `fortify.limiters.two-factor` option defaults to Fortify's `two-factor` named limiter.

The published configuration sets the login and passkey limiters to `login` and `passkeys`, and the published `App\Providers\FortifyServiceProvider` registers matching named rate limiters.

When a login rate limiter is configured, Fortify automatically applies the corresponding `throttle` middleware to its login route, so you do not need to attach this middleware manually.

Fortify's `two-factor` limiter allows five attempts per minute for each challenged account and guard. Changing the request's IP address does not reset that account's limit, and users behind the same IP address do not share a limit. If the challenged account is unexpectedly missing from the login session, the limiter falls back to that session's ID.

You may set `fortify.limiters.two-factor` to a different throttle string or named limiter. Registering another limiter named `two-factor` from your application provider replaces Fortify's default.

Email verification, resend, and password confirmation routes are always rate limited. By default, they use Fortify's `fortify.verification` and `fortify.confirm-password` named limiters, each allowing six requests per minute per authenticated user and guard so the two flows and different guards do not share a counter. Omitting `fortify.limiters.verification` or `fortify.limiters.confirm-password` keeps these defaults, while another throttle string or named limiter customizes them.

Fortify's `LoginRateLimiter::throttleKeyFor()` resolves the user from the active guard's provider and scopes the bucket to the guard, resolved user identifier, and request IP (`guard|user:id|ip`). When no user can be resolved or the guard has no provider, it falls back to a separate username-prefixed key using the normalized username (`guard|username:value|ip`):

```php
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Http\Request;
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\RateLimiter;

$loginRateLimiter = $this->app->make(LoginRateLimiter::class);

RateLimiter::for('login', function (Request $request) use ($loginRateLimiter): Limit {
    return Limit::perMinute(5)->by($loginRateLimiter->throttleKeyFor($request));
});
```

<a name="registration"></a>
## Registration

Fortify creates users through the published `App\Actions\Fortify\CreateNewUser` action. Customize that action for your application's validation, user model, tenant, and guard requirements.

The action must implement `Hypervel\Fortify\Contracts\CreatesNewUsers`:

```php
use Hypervel\Contracts\Auth\Authenticatable;
use SensitiveParameter;

public function create(#[SensitiveParameter] array $input): Authenticatable
{
    // Validate input and create the correct user model.
}
```

The `SensitiveParameter` attribute keeps the submitted password out of exception stack traces.

After registration, Fortify logs the created user into the current default guard.

<a name="password-resets"></a>
## Password Resets

Fortify sends reset links and resets passwords through Hypervel's password broker services. Fortify resolves the broker from the selected guard:

1. Resolve the current guard name.
2. Read `auth.guards.{guard}.passwords`.
3. Use the named broker from `auth.passwords`.

If the selected guard does not declare a `passwords` broker, Hypervel throws a configuration exception naming the guard and the key to add.

If multiple user providers may share email addresses, use separate password reset token tables or cache stores per broker so one provider's token does not replace another provider's token for the same email address.

Customize password reset behavior in the published `ResetUserPassword` action.

If a model listener cancels the final remember token save, Fortify throws `Hypervel\Database\Eloquent\ModelWriteCanceledException` before dispatching `PasswordReset`.

<a name="email-verification"></a>
## Email Verification

Enable email verification with `Features::emailVerification()` and make your user model implement `Hypervel\Contracts\Auth\MustVerifyEmail`.

The built-in routes include:

<div class="content-list" markdown="1">

- `verification.notice`
- `verification.verify`
- `verification.send`

</div>

<a name="profile-information"></a>
## Profile Information

Enable profile information updates with `Features::updateProfileInformation()`. The published `UpdateUserProfileInformation` action clears `email_verified_at` when the email address changes. It sends a new verification notification only if the user implements `Hypervel\Contracts\Auth\MustVerifyEmail`. Adapt the published actions if your guard uses a different user model or schema.

<a name="passwords"></a>
## Passwords

Enable password updates with `Features::updatePasswords()`. Customize the published `UpdateUserPassword` action.

Hypervel Fortify uses Hypervel's framework password rule directly. Laravel Fortify's deprecated `Rules\Password` compatibility wrapper is not included.

<a name="password-confirmation"></a>
## Password Confirmation

Fortify supports password confirmation through the `password.confirm` middleware and built-in confirmation routes. Password confirmation uses the current default guard. Confirmation is stored per guard, and lockout throttling for login attempts is also scoped per guard.

You may customize password confirmation:

```php
use Hypervel\Fortify\Fortify;

Fortify::confirmPasswordsUsing(function ($user, ?string $password): bool {
    return $password === 'known-test-password';
});
```

Register this callback during boot or tests only.

<a name="two-factor-authentication"></a>
## Two-Factor Authentication

Enable two-factor authentication with `Features::twoFactorAuthentication()`. Your user model should implement `Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser` and use `Hypervel\Fortify\TwoFactorAuthenticatable`:

```php
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser;
use Hypervel\Fortify\TwoFactorAuthenticatable;
use Hypervel\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements TwoFactorAuthenticationUser
{
    use TwoFactorAuthenticatable;
}
```

Your users table must contain Fortify's two-factor columns:

<div class="content-list" markdown="1">

- `two_factor_secret`
- `two_factor_recovery_codes`
- `two_factor_confirmed_at`

</div>

If the `confirmPassword` option is enabled, two-factor management routes require [password confirmation](#password-confirmation). The `confirm` option requires users to verify a valid code before their two-factor configuration is considered fully enabled.

The built-in two-factor routes include:

<div class="content-list" markdown="1">

- `POST /user/two-factor-authentication` enables two-factor authentication.
- `POST /user/confirmed-two-factor-authentication` confirms setup. Send the authenticator code as a string in `one_time_password` to preserve leading zeros. Browser validation errors use the `confirmTwoFactorAuthentication` bag by default.
- `GET /user/two-factor-qr-code` returns the QR code SVG.
- `GET /user/two-factor-secret-key` returns the decrypted secret key.
- `GET /user/two-factor-recovery-codes` returns the user's recovery codes.
- `POST /user/two-factor-recovery-codes` regenerates recovery codes.
- `DELETE /user/two-factor-authentication` disables two-factor authentication.

</div>

Fortify stores recovery codes as one encrypted JSON value. When a recovery code is used, Hypervel Fortify replaces the exact decoded JSON array entry and re-encrypts the whole JSON value.

If a model listener cancels a two-factor change or recovery code replacement, Fortify throws `Hypervel\Database\Eloquent\ModelWriteCanceledException` before sending the success event.

You may customize how recovery codes are generated by registering a callback in the `boot` method of your application's `App\Providers\FortifyServiceProvider` class. Fortify invokes the callback once for each recovery code it generates:

```php
use Hypervel\Fortify\Fortify;
use Hypervel\Support\Str;

public function boot(): void
{
    Fortify::generateRecoveryCodesUsing(fn (): string => Str::upper(Str::random(16)));
}
```

The two-factor provider defaults to 32-character TOTP secrets. The optional `window` feature option is step-based: a value of `1` accepts the previous, current, and next 30-second periods. Accepted TOTP codes are cached for the full accepted window to prevent replay for as long as Fortify still accepts the code. Fortify records them with an atomic `add()` on the [coordination store](/docs/{{version}}/cache#coordination-store). Clearing this store permits replay while a code remains valid. Verification fails if the cache throws. Hypervel Fortify uses fresh OTPHP TOTP objects with an injected clock, so verification does not mutate shared TOTP engine state in a Swoole worker.

During login, users with enabled two-factor authentication are redirected to the two-factor challenge route. JSON login requests receive a response containing a `two_factor` boolean. Send either `one_time_password` or `recovery_code` as a string to `POST /two-factor-challenge`. Validation errors use the same field names. Neither credential is saved in [old input](/docs/{{version}}/sensitive-data#old-input).

Verify codes outside any transaction that could undo their consumption. Fortify rejects a recovery code inside a transaction on the user’s connection and rejects a valid TOTP inside a transaction on the replay store’s connection. For TOTP, you can use Redis or a separate `DB_CACHE_CONNECTION`. Once consumed, a code stays spent even if a later login step fails.

Submitting `force=true` to the two-factor enable route rotates the user's secret and recovery codes. When two-factor confirmation is enabled, this also clears the previous confirmation so the new secret must be confirmed before it becomes active.

<a name="passkeys"></a>
## Passkeys

Fortify supports passkey authentication using WebAuthn. Passkeys allow users to authenticate without passwords using platform authenticators such as Face ID, Touch ID, Windows Hello, or hardware security keys.

<a name="enabling-passkeys"></a>
### Enabling Passkeys

To get started, ensure the `passkeys` feature is enabled in your application's `fortify` configuration file. Fortify will then register its passkey login, confirmation, registration, and deletion routes:

```php
use Hypervel\Fortify\Features;

'features' => [
    // ...
    Features::passkeys([
        'confirmPassword' => true,
    ]),
],
```

The `confirmPassword` option determines whether Fortify requires [password confirmation](#password-confirmation) before passkeys may be registered or deleted. It defaults to `true`.

Next, ensure your application's `App\Models\User` model implements `Hypervel\Passkeys\Contracts\PasskeyUser` and uses the `Hypervel\Passkeys\PasskeyAuthenticatable` trait:

```php
<?php

namespace App\Models;

use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Notifications\Notifiable;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    use Notifiable, PasskeyAuthenticatable;
}
```

Fortify's passkeys configuration options may be customized using the `passkeys` configuration array in your application's `config/fortify.php` file:

```php
return [
    // ...

    'passkeys' => [
        'relying_party_id' => env('PASSKEYS_RELYING_PARTY_ID'),
        'allowed_origins' => env('PASSKEYS_ALLOWED_ORIGINS') === null
            ? null
            : env_array('PASSKEYS_ALLOWED_ORIGINS'),
        'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config()->nullableString('app.key')),
        'timeout' => (int) env('PASSKEYS_TIMEOUT', 60_000),
    ],
];
```

> [!NOTE]
> Fortify wraps the `hypervel/passkeys` Composer package and configures it for you. If you are using Fortify's passkeys feature, you should configure passkeys using your application's `config/fortify.php` file. You do not need to publish the `hypervel/passkeys` configuration file. Fortify forwards non-null relying party and origin settings along with user handle secret and timeout values, and `passkeys.php` route settings only apply to [standalone passkeys](#standalone-passkeys).

The `relying_party_id` should match your application's domain. The `allowed_origins` array lists the browser origins that may complete passkey registration and authentication. The `user_handle_secret` is used to derive opaque user identifiers, ensuring the same user is recognized across passkey registrations. The `timeout` option controls how long passkey registration and authentication operations may remain active.

When `relying_party_id` or `allowed_origins` is `null` (the default when `PASSKEYS_RELYING_PARTY_ID` / `PASSKEYS_ALLOWED_ORIGINS` are unset), Passkeys falls back to `app.url` at runtime — or to the active tenant's serving domain and origin when [`hypervel/tenancy`](/docs/{{version}}/tenancy#passkeys) is enabled. Leaving those keys `null` in `config/fortify.php` also preserves any explicit value set in `config/passkeys.php`. Explicit empty values (`''` or `[]`) remain explicit and are rejected when a WebAuthn operation first needs them; a configured timeout must be a positive integer.

When your application sets `app.url` to `null` because it has no canonical URL, and neither Tenancy's tenant-domain resolution nor custom resolver callbacks supply relying party settings, configure `PASSKEYS_RELYING_PARTY_ID` and `PASSKEYS_ALLOWED_ORIGINS` explicitly. Fortify will still boot without them, but a WebAuthn operation will reject the missing values when it first needs them.

Set `PASSKEYS_ALLOWED_ORIGINS` to a comma-separated list when WebAuthn ceremonies should be accepted from more than one origin, such as `https://example.com,https://www.example.com`.

If the relying party ID or allowed origins are resolved dynamically, such as for custom domains, multiple clients, or multi-tenant applications, register callbacks during boot:

```php
use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Passkeys\Passkeys;

public function boot(): void
{
    Passkeys::resolveRelyingPartyIdUsing(
        fn (Request $request): string => $request->getHost(),
    );

    Passkeys::allowedOriginsUsing(function (): array {
        $request = RequestContext::getOrNull();

        return $request instanceof Request
            ? ['https://' . $request->getHost()]
            : ['https://example.com'];
    });
}
```

`Passkeys::resolveRelyingPartyIdUsing()` takes priority over `passkeys.relying_party_id` when a request is available, falling back to config without a current request. `Passkeys::allowedOriginsUsing()` always takes priority over `passkeys.allowed_origins` and takes a callback returning an iterable (such as an array or `Collection`) of trusted origins. The relying party ID and allowed origins are separate WebAuthn settings, so register `allowedOriginsUsing()` whenever allowed origins vary at runtime. Static config uses cached WebAuthn ceremony managers; dynamic origins are resolved for each ceremony so origin-specific state does not leak between requests.

The resolved relying party ID must be a registrable-domain suffix of the resolved origins. Otherwise, browsers will reject the WebAuthn ceremony before the server can verify it.

The `user_handle_secret` defaults to the app key for convenience, but production applications should set a dedicated, long-lived value before registering passkeys. Changing it changes generated user handles.

Each user handle is derived from the owner's morph type, table, and primary key. If one relying party serves several tenant databases whose owners can share the same type and key, override `getPasskeyUserHandle()` on your passkey user model to include a stable tenant identifier that does not reveal personal information. Return an ASCII value of at most 64 bytes, such as a hex-encoded HMAC: some platforms corrupt binary user handles, which breaks later sign-ins.

The published configuration applies a dedicated `passkeys` rate limiter to Fortify's passkey login, confirmation, and registration routes. If needed, you may customize it using the `fortify.limiters.passkeys` configuration option and a corresponding `RateLimiter::for(...)` definition, as described in [rate limiting](#rate-limiting).

<a name="passkeys-javascript-client"></a>
### JavaScript Client

If you are building a custom frontend, including a Blade application with browser-side scripts, you may use the [`@laravel/passkeys`](https://www.npmjs.com/package/@laravel/passkeys) package, which is compatible with Fortify's passkey routes. This package handles browser WebAuthn ceremonies and sends requests to Fortify's passkey endpoints.

Install the package via npm:

```shell
npm install @laravel/passkeys
```

Then, you may initiate passkey registration and verification from your frontend:

```js
import { Passkeys } from "@laravel/passkeys";

await Passkeys.register({ name: "MacBook Pro" });
await Passkeys.verify();
```

The frontend package defaults to these backend endpoints:

<div class="content-list" markdown="1">

- `GET /passkeys/login/options`
- `POST /passkeys/login`
- `GET /user/passkeys/options`
- `POST /user/passkeys`

</div>

If your application uses custom passkey endpoint URIs, you may override the routes on a per-call basis:

```js
await Passkeys.verify({
    routes: {
        options: "/passkeys/confirm/options",
        submit: "/passkeys/confirm",
    },
});

await Passkeys.register({
    name: "MacBook Pro",
    routes: {
        options: "/user/passkeys/options",
        submit: "/user/passkeys",
    },
});
```

The package also provides React, Vue, and Svelte helpers via `@laravel/passkeys/react`, `@laravel/passkeys/vue`, and `@laravel/passkeys/svelte`.

If you write your own client instead, send JSON requests with an `Accept: application/json` header and include the normal CSRF token and session cookie. Each options endpoint described below returns a JSON object whose `options` key contains the WebAuthn options.

<a name="authenticating-with-passkeys"></a>
### Authenticating With Passkeys

To authenticate a user with a passkey, your application should first make a GET request to the `/passkeys/login/options` endpoint. This endpoint returns the WebAuthn challenge options that your frontend should pass to `navigator.credentials.get(...)`.

After the browser returns a credential, your application should make a POST request to `/passkeys/login` with the credential payload in a `credential` field. You may also include a boolean `remember` field.

If the request is successful, Fortify will log the user in and return either:

<div class="content-list" markdown="1">

- A redirect response to your intended destination for standard requests.
- A `200` HTTP response containing a JSON payload with a `redirect` key for JSON requests.

</div>

<a name="confirming-password-with-passkeys"></a>
### Confirming Password With Passkeys

For authenticated sessions, Fortify provides passkey confirmation endpoints that satisfy Hypervel's password confirmation requirement for the current session.

To confirm with a passkey, your application should first make a GET request to `/passkeys/confirm/options`. This endpoint returns the WebAuthn challenge options that your frontend should pass to `navigator.credentials.get(...)`.

After the browser returns a credential, your application should make a POST request to `/passkeys/confirm` with the credential payload in a `credential` field.

If the request is successful, Fortify marks the current session as password confirmed for the current guard, so it satisfies that guard's `password.confirm` middleware. Fortify then returns either:

<div class="content-list" markdown="1">

- A redirect response to your intended destination for standard requests.
- A `200` HTTP response containing a JSON payload with a `redirect` key for JSON requests.

</div>

<a name="registering-passkeys"></a>
### Registering Passkeys

To register a passkey for an authenticated user, your application should first make a GET request to `/user/passkeys/options`. This endpoint returns the WebAuthn creation options that your frontend should pass to `navigator.credentials.create(...)`.

After the browser returns a credential, your application should make a POST request to `/user/passkeys` with a `name` field and a `credential` field containing the serialized [`PublicKeyCredential`](https://developer.mozilla.org/en-US/docs/Web/API/PublicKeyCredential) object returned by `navigator.credentials.create(...)`.

If the request is successful, Fortify will return either:

<div class="content-list" markdown="1">

- A redirect back response with a `passkey-registered` status in the session for standard requests.
- A `200` HTTP response with a JSON payload containing a `status` key, along with the newly registered passkey's `id` and `name`, for JSON requests.

</div>

<a name="deleting-passkeys"></a>
### Deleting Passkeys

To delete a passkey, your application should make a DELETE request to `/user/passkeys/{passkey}`.

If the request is successful, Fortify will return either:

<div class="content-list" markdown="1">

- A redirect back response with a `passkey-deleted` status in the session for standard requests.
- A `200` HTTP response with a JSON payload containing a `status` key for JSON requests.

</div>

<a name="customizing-passkeys"></a>
### Customizing Passkeys

You may prevent a valid passkey from signing in by registering a callback during boot. Return `false` to stop authentication, or throw a `ValidationException` when you need a custom message:

```php
use Hypervel\Http\Request;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Validation\ValidationException;

Passkeys::authorizeLoginUsing(function (Request $request, PasskeyUser $user, Passkey $passkey): bool {
    if ($user->is_suspended) {
        throw ValidationException::withMessages([
            'credential' => ['This account has been suspended.'],
        ]);
    }

    return true;
});
```

The built-in `GET /passkeys/confirm/options` endpoint saves the signed-in user's verification options in the session. If you generate fresh options when the browser submits the credential, the challenge will change and verification will fail.

In a custom POST handler, inject `Hypervel\Passkeys\Http\Requests\PasskeyVerificationRequest $request` and `Hypervel\Passkeys\Actions\VerifyPasskey $verify`. Use the saved options and pass the signed-in user to the verifier so it checks ownership before you confirm the session.

```php
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkeys;

$guardName = Passkeys::guardName();
$user = Passkeys::guard()->user();

if (! $user instanceof PasskeyUser) {
    abort(403);
}

$verify($request->credential(), $request->verificationOptions(), $user);

$request->session()->passwordConfirmed($guardName);
```

The five core actions may be extended and rebound in your service provider: `GenerateRegistrationOptions`, `StorePasskey`, `GenerateVerificationOptions`, `VerifyPasskey`, and `DeletePasskey`. Extending `GenerateRegistrationOptions::authenticatorSelection()` lets an application restrict registration to platform or roaming authenticators:

```php
use App\Actions\StorePasskey as CustomStorePasskey;
use Hypervel\Passkeys\Actions\StorePasskey;

public function register(): void
{
    $this->app->singleton(StorePasskey::class, CustomStorePasskey::class);
}
```

The package actions are stateless and normally live for the worker lifetime. Use a `bind` or `scoped` binding instead only when your custom action deliberately owns fresh or request-scoped state.

To change lower-level WebAuthn ceremony steps or algorithms, configure the ceremony factory during boot. For example, the following configuration accepts only ES256 credentials:

```php
use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Hypervel\Passkeys\Support\WebAuthn;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;

WebAuthn::configureCeremonyStepManagerFactoryUsing(
    static function (CeremonyStepManagerFactory $factory): CeremonyStepManagerFactory {
        $factory->setAlgorithmManager(Manager::create()->add(ES256::create()));

        return $factory;
    },
);
```

Passkey responses are also container contracts. Registration responses are transient because each response receives its new passkey; login, confirmation, and deletion responses are singleton bindings:

```php
use App\Http\Responses\PasskeyConfirmationResponse as ConfirmationResponse;
use App\Http\Responses\PasskeyDeletedResponse as DeletedResponse;
use App\Http\Responses\PasskeyLoginResponse as LoginResponse;
use App\Http\Responses\PasskeyRegistrationResponse as RegistrationResponse;
use Hypervel\Passkeys\Contracts\PasskeyConfirmationResponse;
use Hypervel\Passkeys\Contracts\PasskeyDeletedResponse;
use Hypervel\Passkeys\Contracts\PasskeyLoginResponse;
use Hypervel\Passkeys\Contracts\PasskeyRegistrationResponse;

public function register(): void
{
    $this->app->bind(PasskeyRegistrationResponse::class, RegistrationResponse::class);
    $this->app->singleton(PasskeyLoginResponse::class, LoginResponse::class);
    $this->app->singleton(PasskeyConfirmationResponse::class, ConfirmationResponse::class);
    $this->app->singleton(PasskeyDeletedResponse::class, DeletedResponse::class);
}
```

The orphan-pruning command resolves `PruneOrphanedPasskeys` from the container, so applications with a custom ownership strategy may extend and register that action separately:

```php
use App\Actions\PruneOrphanedPasskeys as CustomPruner;
use Hypervel\Passkeys\Actions\PruneOrphanedPasskeys;

public function register(): void
{
    $this->app->singleton(PruneOrphanedPasskeys::class, CustomPruner::class);
}
```

Passkeys dispatches `PasskeyRegistered`, `PasskeyVerified`, and `PasskeyDeleted` after each operation succeeds. If a model listener cancels the write, the action throws `Hypervel\Database\Eloquent\ModelWriteCanceledException` before dispatching the event. Verification must save the updated credential before login can proceed.

<a name="passkey-models"></a>
### Passkey Models

Every model that owns passkeys should implement `Hypervel\Passkeys\Contracts\PasskeyUser` and use `Hypervel\Passkeys\PasskeyAuthenticatable`, as shown when [enabling passkeys](#enabling-passkeys). You may override the name and username that authenticators display:

```php
use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;

    public function getPasskeyDisplayName(): string
    {
        return $this->name;
    }

    public function getPasskeyUsername(): string
    {
        return $this->email;
    }
}
```

The display name is shown prominently by authenticators, while the username identifies the account. The trait defaults to common `name` and `email` attributes and then falls back to the model's authentication identifier.

Passkeys use a polymorphic `user` relation by default, backed by `user_type` and `user_id` columns. This lets one application store passkeys for multiple authenticatable model classes in the same `passkeys` table.

Passwordless passkey login is scoped to the selected guard provider's Eloquent model. A passkey registered to an `Admin` model cannot authenticate a `User` guard, even if the credential ID exists.

The `{passkey}` route binding is scoped to the currently authenticated passkey owner. An authenticated user receives the same not-found response for another user's passkey as for an identifier that does not exist. This owner scope also applies to application routes that use a `{passkey}` parameter; administrative routes that manage another user's passkeys should use a different parameter name and query that passkey explicitly.

Passwordless login looks up the owner by the value stored in `passkeys.user_id`. Use matching key types in both tables. Choose integer keys, `uuid()` or `ulid()`.

The default migration uses Hypervel's configured morph key type. Applications using UUID or ULID owner keys should configure the framework morph key type before running the passkeys migration, and every owner model sharing the `passkeys` table must use that same key type. A custom migration must store at least 1,364 case-sensitive characters in `credential_id` and preserve its unique index.

To customize the passkey record itself, extend the package model and select it during boot:

```php
use App\Models\Passkey;
use Hypervel\Passkeys\Passkeys;

Passkeys::usePasskeyModel(Passkey::class);
```

Passkeys and their owners can use separate databases. Configure each connection on its model. The `user` relationship uses the owner model's connection, falling back to the current default. Verification locks the credential on the passkey writer. Passwordless login also reads the owner from the owner's writer.

<a name="authenticator-icons"></a>
### Authenticator Icons

Each passkey's `authenticator` attribute contains the name of the password manager or device that created it, such as "Google Password Manager" or "1Password". Passkeys also expose the authenticator's icon as a `data:` URI in light and dark variants:

```php
$passkey->authenticator_icon_light;
$passkey->authenticator_icon_dark;
```

All three return `null` when the authenticator is unrecognized, and the icons also return `null` when the authenticator has no icon.

Icons are not serialized by default, since the icon data is considerably larger than the name. To include them in `toArray()` / `toJson()`, append them per instance:

```php
$passkey->append(['authenticator_icon_light', 'authenticator_icon_dark']);
```

Or on every passkey, by appending them on a [custom passkey model](#passkey-models):

```php
use Hypervel\Passkeys\Passkey as BasePasskey;

class Passkey extends BasePasskey
{
    protected array $appends = ['authenticator', 'authenticator_icon_light', 'authenticator_icon_dark'];
}
```

You may also resolve an icon directly from an AAGUID. Icon data is loaded lazily, so resolving a name never loads it:

```php
use Hypervel\Passkeys\Support\Aaguids;

Aaguids::iconFor($aaguid);                 // light by default
Aaguids::iconFor($aaguid, theme: 'dark');
```

<a name="passkey-cleanup"></a>
### Passkey Cleanup

`PasskeyAuthenticatable` deletes passkeys when an Eloquent instance is permanently deleted. A canceled delete or reversible soft delete keeps them. If you delete the owner inside a transaction, passkeys on the same connection are deleted in that transaction. Cleanup on another connection waits for commit so a rollback leaves the owner's passkeys intact.

Polymorphic ownership cannot provide database-level cascading deletes for every owner table. Mass deletes, quiet deletes, and raw SQL can bypass model events and leave orphaned passkeys. Hypervel Passkeys includes a cleanup command:

```shell
php artisan passkeys:prune-orphans
```

Preview cleanup without deleting rows:

```shell
php artisan passkeys:prune-orphans --dry-run
```

Control the scan size with `--chunk`:

```shell
php artisan passkeys:prune-orphans --chunk=500
```

Applications that delete owners outside Eloquent instance deletes should run this command on a schedule or delete passkeys explicitly in the same maintenance job.

If your application stores morph aliases in `user_type`, register the morph map before pruning. The command reads owners from each model's write connection to avoid replica lag, and skips any owner type it cannot resolve to an Eloquent model, whether that is an unregistered alias, a renamed or deleted class, or a class that is not a model. It reports each skipped type as a warning and never deletes credentials whose owner it cannot verify. In multi-tenant applications, run this command centrally; see [Tenancy passkeys](/docs/{{version}}/tenancy#passkeys).

<a name="standalone-passkeys"></a>
### Standalone Passkeys

Fortify installs and configures `hypervel/passkeys` for Fortify-owned routes. Applications using Passkeys without Fortify may publish the standalone package config and migrations:

```shell
php artisan vendor:publish --tag=passkeys-config
php artisan vendor:publish --tag=passkeys-migrations
php artisan migrate
```

Standalone routes use the following configuration options:

| Option | Description |
| --- | --- |
| `guard` | The guard selected for standalone routes. An omitted or null value uses the current request guard. |
| `middleware` | The required middleware applied to every standalone route. |
| `management_middleware` | The required additional middleware applied when creating or deleting passkeys. |
| `throttle` | The throttle middleware applied to passkey login, confirmation, and registration endpoints. Omission uses `throttle:6,1`; null disables throttling. |

Call `Passkeys::ignoreRoutes()` during boot before registering your own endpoints:

```php
use Hypervel\Passkeys\Passkeys;

Passkeys::ignoreRoutes();
```

<a name="swoole-and-worker-state"></a>
## Swoole And Worker State

Hypervel workers are long-lived. Fortify and Passkeys expose static configuration methods for boot-time setup, and those callbacks or bindings persist for the worker lifetime.

Call these only during application boot or tests:

<div class="content-list" markdown="1">

- `Fortify::authenticateUsing()`
- `Fortify::authenticateThrough()`
- `Fortify::loginThrough()`
- `Fortify::confirmPasswordsUsing()`
- `Fortify::redirectUsing()`
- `Fortify::ignoreRoutes()`
- `Fortify::viewPrefix()`
- `Fortify::viewNamespace()`
- `Fortify::encryptUsing()`
- `Fortify::createUsersUsing()`
- `Fortify::updateUserProfileInformationUsing()`
- `Fortify::updateUserPasswordsUsing()`
- `Fortify::resetUserPasswordsUsing()`
- `Fortify::generateRecoveryCodesUsing()`
- `Fortify::redirectUserForTwoFactorAuthenticationUsing()`
- `Features::twoFactorAuthentication($options)`
- `Features::passkeys($options)`
- `Passkeys::usePasskeyModel()`
- `Passkeys::authorizeLoginUsing()`
- `Passkeys::resolveRelyingPartyIdUsing()`
- `Passkeys::allowedOriginsUsing()`
- `Passkeys::redirectUsing()`
- `Passkeys::ignoreRoutes()`
- `WebAuthn::configureCeremonyStepManagerFactoryUsing()`

</div>

Do not call `config()->set()` or mutate Fortify / Passkeys static configuration from request handlers. Per-request decisions should use request data, session data, middleware, the current guard selected by `Auth::shouldUse()`, or request-aware callbacks registered during boot.

<a name="credits"></a>
## Credits

Hypervel Fortify began as a port of [Laravel Fortify](https://github.com/laravel/fortify) and has been adapted for Hypervel's framework architecture and coroutine runtime.
