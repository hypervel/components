# Hypervel Passkeys

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
    - [Routes](#routes)
- [Using Passkeys](#using-passkeys)
    - [JavaScript Client](#passkeys-javascript-client)
    - [Authenticating With Passkeys](#authenticating-with-passkeys)
    - [Confirming Password With Passkeys](#confirming-password-with-passkeys)
    - [Registering Passkeys](#registering-passkeys)
    - [Deleting Passkeys](#deleting-passkeys)
- [Customizing Passkeys](#customizing-passkeys)
    - [Passkey Models](#passkey-models)
    - [Authenticator Icons](#authenticator-icons)
- [Passkey Cleanup](#passkey-cleanup)
- [Swoole And Worker State](#swoole-and-worker-state)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Hypervel Passkeys lets users sign in with Face ID, Touch ID, Windows Hello, or a hardware security key. The package provides WebAuthn endpoints for signing in, confirming a session, and managing passkeys. Your application provides the screens that call them.

<a name="installation"></a>
## Installation

Install the package with Composer, then publish its configuration and migration. If your users have UUID or ULID keys, [configure the morph key type](#passkey-models) before running `php artisan migrate`.

```shell
composer require hypervel/passkeys
php artisan vendor:publish --tag=passkeys-config
php artisan vendor:publish --tag=passkeys-migrations
php artisan migrate
```

Use a session guard with an Eloquent user provider. Your user model must implement `Hypervel\Passkeys\Contracts\PasskeyUser` and use the `Hypervel\Passkeys\PasskeyAuthenticatable` trait.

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

By default, users must [sign in](/docs/{{version}}/authentication#authenticating-users) and [confirm their password](/docs/{{version}}/authentication#password-confirmation) to register their first passkey. Serve your confirmation screen at a route named `password.confirm` for browser redirects. JSON requests that require confirmation receive a `423` response. Once users have a passkey, they can also [confirm with it](#confirming-password-with-passkeys).

<a name="configuration"></a>
## Configuration

You can customize the WebAuthn settings in `config/passkeys.php`.

| Setting | Environment Variable | Default |
| --- | --- | --- |
| `relying_party_id` | `PASSKEYS_RELYING_PARTY_ID` | Host of `app.url` |
| `allowed_origins` | `PASSKEYS_ALLOWED_ORIGINS` | An array containing `app.url` |
| `user_handle_secret` | `PASSKEYS_USER_HANDLE_SECRET` | `app.key` |
| `timeout` | `PASSKEYS_TIMEOUT` | 60,000 milliseconds |

The relying party ID and allowed origins fall back to `app.url` at runtime when their settings are `null`. If your application has no canonical URL, set both values explicitly or provide callbacks. An empty ID or origin list is rejected when used. The browser timeout must be a positive integer.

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

<a name="routes"></a>
### Routes

Passkeys registers its routes automatically. You can change the guard and middleware in `config/passkeys.php`.

| Option | Description |
| --- | --- |
| `guard` | The guard used for all passkey routes. The default, `null`, uses the current request guard. |
| `middleware` | Middleware applied to every route. Defaults to `['web']`. |
| `management_middleware` | Additional middleware for registration options, registration, and deletion. Defaults to `['password.confirm']`. |
| `throttle` | Throttles login, confirmation, and registration, including their options endpoints. Defaults to `throttle:6,1`. Set it to `null` to disable throttling. |

If your application selects a guard per request, call `Auth::shouldUse()` in middleware before `guest`, `auth`, or `password.confirm` runs. Leave `passkeys.guard` set to `null` so the routes use the selected guard.

To register your own routes, call `Passkeys::ignoreRoutes()` in the `register` method of your application's `AppServiceProvider` before the package boots.

```php
use Hypervel\Passkeys\Passkeys;

public function register(): void
{
    Passkeys::ignoreRoutes();
}
```

<a name="using-passkeys"></a>
## Using Passkeys

<a name="passkeys-javascript-client"></a>
### JavaScript Client

The [`@laravel/passkeys`](https://www.npmjs.com/package/@laravel/passkeys) JavaScript client handles WebAuthn in the browser and sends requests to the built-in endpoints.

Install the package via npm:

```shell
npm install @laravel/passkeys
```

Use these calls on separate screens. Call `register` from the signed-in user's account settings and `verify` from your login screen.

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

You can override the endpoints for each call. For example, a signed-in user can call `verify` with the confirmation endpoints or `register` with the registration endpoints.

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

After login, Passkeys redirects the user to their intended URL or the [shared signed-in destination](/docs/{{version}}/authentication#redirecting-authenticated-users). JSON requests receive a `200` response with the URL in the `redirect` field. To override the fallback for passkey login, register a `Passkeys::redirectUsing()` callback during boot.

<a name="confirming-password-with-passkeys"></a>
### Confirming Password With Passkeys

Your application's `password.confirm` screen can offer passkey confirmation to signed-in users who have already registered a passkey.

To confirm with a passkey, your application should first make a GET request to `/passkeys/confirm/options`. This endpoint returns the WebAuthn challenge options that your frontend should pass to `navigator.credentials.get(...)`.

After the browser returns a credential, your application should make a POST request to `/passkeys/confirm` with the credential payload in a `credential` field.

After verification, Passkeys marks the current session as confirmed for the current guard and redirects to the intended URL. JSON requests receive a `200` response with the URL in the `redirect` field.

<a name="registering-passkeys"></a>
### Registering Passkeys

To register a passkey for an authenticated user, your application should first make a GET request to `/user/passkeys/options`. This endpoint returns the WebAuthn creation options that your frontend should pass to `navigator.credentials.create(...)`.

After the browser returns a credential, your application should make a POST request to `/user/passkeys` with a `name` field and a `credential` field containing the serialized [`PublicKeyCredential`](https://developer.mozilla.org/en-US/docs/Web/API/PublicKeyCredential) object returned by `navigator.credentials.create(...)`.

After registration, Passkeys redirects back with a `passkey-registered` session status. JSON requests receive a `200` response with the `status`, `id`, and `name` of the newly registered passkey.

<a name="deleting-passkeys"></a>
### Deleting Passkeys

To delete a passkey, your application should make a DELETE request to `/user/passkeys/{passkey}`.

After deletion, Passkeys redirects back with a `passkey-deleted` session status. JSON requests receive a `200` response with the same `status`.

<a name="customizing-passkeys"></a>
## Customizing Passkeys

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

Passkeys dispatches `PasskeyRegistered`, `PasskeyVerified`, and `PasskeyDeleted` after their corresponding operation succeeds. You may listen for these events using Hypervel's normal event listener conventions.

<a name="passkey-models"></a>
### Passkey Models

Every model that owns passkeys should implement `Hypervel\Passkeys\Contracts\PasskeyUser` and use `Hypervel\Passkeys\PasskeyAuthenticatable`, as shown when [installing the package](#installation). You may override the name and username that authenticators display:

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

The default migration uses Hypervel's configured morph key type. For UUID or ULID owner keys, call `Schema::morphUsingUuids()` or `Schema::morphUsingUlids()` in your service provider's `boot` method. Every owner model sharing the `passkeys` table must use the same key type. A custom migration must store at least 1,364 case-sensitive characters in `credential_id` and preserve its unique index.

To customize the passkey record itself, extend the package model and select it during boot:

```php
use App\Models\Passkey;
use Hypervel\Passkeys\Passkeys;

Passkeys::usePasskeyModel(Passkey::class);
```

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
## Passkey Cleanup

`PasskeyAuthenticatable` deletes related passkeys during normal Eloquent instance deletes and force deletes. Reversible soft deletes preserve passkeys.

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

If your application stores morph aliases in `user_type`, register the morph map before pruning. The command reads owners from each model's write connection to avoid replica lag, and skips any owner type it cannot resolve to an Eloquent model, whether that is an unregistered alias, a renamed or deleted class, or a class that is not a model. It reports each skipped type as a warning and never deletes credentials whose owner it cannot verify.

<a name="swoole-and-worker-state"></a>
## Swoole And Worker State

Hypervel workers are long-lived. Call the following methods only during application boot or tests because their settings persist across requests.

<div class="content-list" markdown="1">

- `Passkeys::usePasskeyModel()`
- `Passkeys::authorizeLoginUsing()`
- `Passkeys::resolveRelyingPartyIdUsing()`
- `Passkeys::allowedOriginsUsing()`
- `Passkeys::redirectUsing()`
- `Passkeys::ignoreRoutes()`
- `WebAuthn::configureCeremonyStepManagerFactoryUsing()`

</div>

Do not call `config()->set()` or mutate Passkeys static configuration from request handlers. Per-request decisions should use request data, session data, middleware, the current guard selected by `Auth::shouldUse()`, or request-aware callbacks registered during boot.

<a name="credits"></a>
## Credits

Hypervel Passkeys began as a port of [Laravel Passkeys Server](https://github.com/laravel/passkeys-server) and has been adapted for Hypervel's coroutine runtime.
