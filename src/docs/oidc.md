# OpenID Connect

- [Installation](#installation)
- [Authorization and ID Tokens](#authorization-and-id-tokens)
- [User Identity](#user-identity)
- [Profile Claims](#profile-claims)
- [Pairwise Subjects](#pairwise-subjects)
- [Authentication Evidence](#authentication-evidence)
- [Client Metadata](#client-metadata)
- [Models and Storage](#models-and-storage)
- [UserInfo](#userinfo)
- [Browser Sessions and Logout](#browser-sessions-and-logout)
    - [Back-Channel Delivery](#back-channel-delivery)
- [Signing Key Retention](#signing-key-retention)

OpenID Connect adds user identity to OAuth authorization. This package builds on [Passport](/docs/{{version}}/passport) and uses its clients, credentials, signing keys and consent. Applications supply their login experience, profile data and authentication policy.

<a name="installation"></a>
## Installation

Install the package alongside Passport, then publish its configuration and migrations:

```shell
composer require hypervel/oidc
php artisan vendor:publish --tag=oidc-config
php artisan vendor:publish --tag=oidc-migrations
php artisan migrate
```

Configure Passport's HTTPS issuer and signing keys first. Keep its login, confirmation, account-selection and consent views configured as described in the [Passport authorization code guide](/docs/{{version}}/passport#authorization-code-grant). Browser interactions use the normal `web` middleware and a session store with shared session-blocking locks. OIDC does not provide a separate login system.

Discovery is available at `{issuer}/.well-known/openid-configuration`. It publishes Passport's authorization, token and key endpoints alongside OIDC's UserInfo and logout endpoints. The default OIDC routes are:

| Route name | Method and path |
| --- | --- |
| `oidc.userinfo` | GET or POST `/oidc/userinfo` |
| `oidc.logout` | GET `/oidc/logout` |
| `oidc.logout.store` | POST `/oidc/logout` |
| `oidc.logout.confirm` | POST `/oidc/logout/confirm` |

The `oidc.middleware` list applies to every OIDC route, including discovery. Use it for tenant resolution or other protocol-wide middleware; do not add `web`, browser authentication or CSRF middleware to this list. Change `oidc.path` and `oidc.middleware` for your application, or call `Oidc::ignoreRoutes()` in your application's provider `register()` method and mount them inside your own route group (without a route name prefix) with `Oidc::routes()`. Preserve the browser routes' web middleware, frame protection and session blocking if you define custom routes. The protocol logout POST and UserInfo do not use browser authentication or CSRF middleware.

For browser-based relying parties, include the UserInfo and discovery paths in the application's `config/cors.php` paths, alongside Passport's token and key endpoints. Use the framework's CORS middleware and configure the permitted origins, methods and headers for your clients; OIDC does not maintain a second CORS policy.

<a name="authorization-and-id-tokens"></a>
## Authorization and ID Tokens

Clients request `openid` through Passport's authorization code flow, normally with PKCE. Additional scopes such as `profile` and `email` request profile claims. The token response includes an RS256 `id_token` addressed to the client ID used at authorization, including a stateless identifier or resolver URL. Refreshed ID tokens retain that audience. Use the access token when calling APIs. ID tokens expire after `oidc.id_token_lifetime` seconds, independently of access tokens and browser sessions.

Include `redirect_uri` in each authorization request, even when the client has only one registered callback.

The authorization request may include `nonce`, `max_age`, `acr_values`, `login_hint`, `id_token_hint` and a JSON `claims` parameter. These also work inside Passport pushed authorization requests. The package uses Passport's existing confirmation and account-selection flows when the request requires them; `prompt=none` returns a protocol error if interaction is necessary.

Claim permissions are presented through Passport's `permissions['oidc.claims']` namespace. Your consent view may let the user deselect them using Passport's normal permission fields. Only the approved names can be released, even when a broad scope also requests them. Scope-based profile claims are returned from UserInfo; explicitly requesting `claims.id_token` adds allowed claims to the ID token.

Request `offline_access` and `prompt=consent` when the client needs a refresh token. A new grant requires explicit approval or an application's trusted authorization-skip policy; a remembered consent alone does not approve offline access. Refresh keeps the original subject, authentication evidence and approved claims, issues fresh token timestamps, and omits the original nonce. Any existing application refresh policy still applies.

Passport's device flow also returns identity tokens when the user approves `openid`. The approving browser's nonce and session are not the device's identity context. Device tokens have no browser `sid`, and signing out of that browser does not revoke the device's offline grant.

<a name="user-identity"></a>
## User Identity

Your user model implements `OidcAuthenticatable` alongside Passport's `HasApiTokens` trait. The `HasOidcIdentity` trait supplies stable subject identifiers and a default profile:

```php
use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Passport\HasApiTokens;
use Hypervel\Oidc\Concerns\HasOidcIdentity;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;

class User extends Authenticatable implements OidcAuthenticatable
{
    use HasApiTokens;
    use HasOidcIdentity;
}
```

A subject identifies the user to a client. The default subject hashes the approving guard's provider name and the user's identifier. It remains stable when the user's email, application key or signing key changes. Different providers have different subjects even when they use the same model and identifiers.

You may override `getOidcSubject(string $provider): string` when your application already has durable user identifiers. Return a nonempty ASCII string of at most 255 characters. Do not use an email address or another field that can change. The default hash is not intended to hide small, guessable numeric identifiers.

<a name="profile-claims"></a>
## Profile Claims

`getOidcClaims(Token $token): array` returns the profile data your application can release. The default implementation reads already-loaded name and email attributes. It returns `email_verified` only when the user implements the framework's `MustVerifyEmail` contract. It does not load relationships or expose arbitrary attributes.

Override this method to return application-specific data:

```php
use Hypervel\Passport\Token;

public function getOidcClaims(Token $token): array
{
    return [
        'name' => $this->name,
        'email' => $this->email,
        'department' => $this->department_name,
    ];
}
```

Only access relationships your requested claims need. Returning a value does not automatically authorize its release: the scope-to-claim policy, client limits and the user's approved claim names also apply. Protocol claims such as `iss`, `sub`, `aud`, `auth_time` and `sid` belong to the package and cannot be replaced by profile data. Passport also reserves `passport_client_id` to identify the stored registration. The OAuth fields `client_id` and `scopes`, and the logout `events` claim, are also reserved so profile data cannot give an ID token the shape of another signed credential.

Configure available profile data through `oidc.scope_claims`. Standard defaults include `profile`, `email`, `address` and `phone`. Requested claim values are constraints: a value that does not match is omitted. Values are compared as the JSON the client receives, so an object never matches a list. Optional `auth_time` and `amr` follow these constraints; when `max_age`, an essential request or client policy requires `auth_time`, the actual authentication timestamp is returned. Ordinary claims marked essential may still be omitted; required subject or authentication-assurance constraints have separate protocol checks.

<a name="pairwise-subjects"></a>
## Pairwise Subjects

Public subjects are stable across clients. Pairwise subjects provide a different identifier for each client sector. Clients sharing a validated sector share the same pairwise subject for a user under the same issuer.

Set `OIDC_PAIRWISE_SECRET` to a durable random secret of at least 32 bytes before registering pairwise clients. Preserve it when moving the issuer to another deployment. It is independent of `app.key` and Passport signing-key rotation. Changing it changes pairwise subjects.

A pairwise client without `sector_identifier_uri` must have one hostname across its redirect URIs. Clients with different redirect hosts, or native callbacks without a host, register an HTTPS sector document containing every registered redirect URI. The document is fetched and validated during registration or metadata updates, not during ordinary authentication requests.

<a name="authentication-evidence"></a>
## Authentication Evidence

The package tracks actual authentication time separately from the lifetime of a browser session. An authenticated test fake or a restored session does not by itself establish when the user last proved their identity.

Password and passkey confirmation use the framework's guard-scoped `passwordConfirmed` session method. Its `PasswordConfirmed` event updates the time and clears previous assurance, because the generic event does not establish which factors were used. A custom authentication flow can record its known assurance after recording confirmation:

```php
use Hypervel\Oidc\AuthenticationContext;

$request->session()->passwordConfirmed('web');
$authentication->recordAuthentication(
    'web',
    acr: 'urn:example:mfa',
    amr: ['pwd', 'otp'],
);
```

Inject `AuthenticationContext` into the class performing this work. Fortify and Passkeys confirmation-response bindings run after the session confirmation and can record the assurance established by their flow. Use assurance values that your authentication process actually proves; a client's request is not evidence.

`authenticationTime($guard)` returns the recorded Unix timestamp or `null` when no evidence matches the current user and provider. `requestedAcrValues()` and `loginHint()` expose validated authorization-request preferences to your login UI across redirects. Browser authorization replaces these session values, and approval clears them; PAR submission does not write them. With multiple tabs, the most recent preferences may be displayed, but the package enforces each interaction's own saved authorization and assurance requirements. A login hint may help display or route the request, but never authenticates the user.

<a name="client-metadata"></a>
## Client Metadata

Clients using `private_key_jwt` must use the exact server issuer as their only assertion audience (`aud`), rather than the token endpoint URL recommended by OIDC Core §9. See Passport's [JWT client assertions](/docs/{{version}}/passport#jwt-client-assertions) for registration and signing requirements.

Use Passport's native registration endpoint for identity metadata. Its complete-document `ClientMetadataValidator` also supports application-managed validation and dispatches the same extension listeners. Omitted optional fields return null so saving the result clears removed destinations and defaults; registration responses omit those nulls. Unsupported optional front-channel logout and request-URI registration metadata is ignored. Unsupported requested signing or encryption protection is rejected. Direct model writes do not run that validation.

MCP's specialized registration endpoint is not an OIDC registration endpoint, so OIDC discovery does not advertise it. You may keep it and provision OIDC clients yourself. To use native OIDC-capable registration with MCP, enable Passport's native dynamic registration and register MCP routes with `Mcp::oauthRoutes(registration: false)`. Explicitly allow the scopes your registration policy permits, including `openid`; both packages use the same clients and authorization server.

The identity fields include subject type, sector URI, ID-token signing algorithm, logout destinations and authentication defaults. ID tokens use RS256. Signed or encrypted UserInfo responses, encrypted ID tokens and request objects are not supported.

`default_max_age` is a nonnegative integer age in seconds. To override it, send `max_age` as a string of decimal digits. Leading zeros are accepted. Signs, spaces and fractions produce `invalid_request`.

`default_acr_values` is an ordered list of assurance preferences, overridden by request assurance values or concrete values in an `acr` claim request. Requesting `acr` without specifying values preserves those preferences. These defaults apply to authorization-endpoint requests, including pushed requests. Device approval ignores them. `require_auth_time` requires a known authentication time in the ID token.

Post-logout callbacks use Passport's HTTPS and native-application URI rules. Back-channel logout destinations require HTTPS and cannot contain a fragment; query parameters are preserved. Server-to-server destinations use Passport's destination policy, including its restrictions on private addresses.

<a name="models-and-storage"></a>
## Models and Storage

The service provider installs OIDC credential and client subclasses when the application still uses Passport's defaults. When [Tenancy](/docs/{{version}}/tenancy#openid-connect) is enabled, OIDC automatically selects its combined tenant-aware credential, client and session models unless you register custom overrides. It preserves explicitly configured application models. Custom client models use `HasOidcClientMetadata`; custom auth-code, device-code, access-token, refresh-token and refresh-family models use `HasOidcContext`. These concerns preserve the existing casts.

The identity migrations add client metadata, nullable credential context and `oidc_client_sessions`. Browser participation belongs on the same database connection as Passport credentials so authorization and redemption can update it atomically. There is no separate token cache or signing-key store.

Custom relying-party session models extend `ClientSession` and are registered with `Oidc::useClientSessionModel()`. Register boot-time model choices in your application's service provider. Do not change them during requests.

<a name="userinfo"></a>
## UserInfo

Send the access token to the named `oidc.userinfo` endpoint using its returned Bearer or DPoP token type. DPoP-bound tokens also require a fresh proof for that request. The endpoint returns `sub` and currently permitted, originally approved profile claims. It requires an actual OpenID user grant; a browser login, machine token or wildcard scope cannot substitute for one. GET and POST responses are not cached.

If you use Passport resource indicators, include the canonical UserInfo URL in the same resource catalog as your APIs:

```php
Passport::tokensCanAccess([
    'https://auth.example.com/oidc/userinfo' => 'Your profile',
    'https://api.example.com' => 'Application API',
]);
```

Request `resource=https://auth.example.com/oidc/userinfo` when obtaining the UserInfo access token. An authorization may request both resources through repeated `resource` parameters and select one at token exchange. A token issued only for the application API cannot call UserInfo. Explicit `claims.userinfo` requests with resource indicators must include the UserInfo resource. Without resource indicators, the ordinary client-audience token remains supported.

UserInfo loads the token's recorded user through its configured provider and resolves claims there. Enable Passport's credential cache and your user-provider cache for high-volume deployments, using shared stores with reliable invalidation. Cold or cache-disabled requests remain supported; OIDC does not add profile queries to ordinary API authentication.

<a name="browser-sessions-and-logout"></a>
## Browser Sessions and Logout

The package keeps an encrypted, HttpOnly `oidc_session_*` cookie for each approving guard. Keep these cookies under the web middleware's encryption; do not add them to encryption exclusions. They use the application's login-cookie domain and path, SameSite=Lax, and Secure in production. Sharing a cookie across subdomains is an explicit application choice.

`oidc.session_lifetime` sets a fixed browser-session lifetime, defaulting to 30 days, starting at first OIDC approval. Ordinary login alone does not create an OIDC cookie. Repeated authorization and remember-cookie restoration do not extend continuity or invent a new authentication time. A genuine login ends previous participation; the next approval starts a fresh browser identity. Reauthentication preserves it. Remember-cookie restoration also ends previous participation if it restores a different user or provider. Each relying party receives its own session identifier (`sid`) for that browser and issuer. Repeated approvals for the same client reuse its participation until it ends.

Register a logout confirmation view in your provider's boot method:

```php
use Hypervel\Oidc\Oidc;

Oidc::logoutView('auth.oidc-logout');
```

The view receives `user`, `client`, `parameters`, `error` and `request`. Preserve the protocol parameters and submit the decision to the confirmation route:

```blade
<form method="POST" action="{{ route('oidc.logout.confirm') }}">
    @csrf
    @foreach ($parameters as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <button type="submit">Sign out</button>
</form>
```

An RP starts logout with `id_token_hint` and, optionally, its registered `post_logout_redirect_uri` and `state`. A valid hint matching the current browser session skips confirmation. Otherwise an authenticated user confirms locally. An invalid request never redirects to the RP. Without a hint, a registered callback may be selected using `client_id`; an authenticated user still confirms.

After application-session expiry, a valid hint matching the unexpired OP cookie can still end that browser's RP participation. Missing or mismatched hints do not. Neither hints nor the continuity cookie restore authentication. Protocol POST initiation redirects to GET with status 303, placing its parameters, including the hint, in that URL; configure access-log handling accordingly.

Ordinary application logout and other-device logout also end the relevant RP participation. Logout does not revoke consent or offline grants. Revoke them explicitly when your application's policy requires it. Without an approved redirect, the default response says “You have been logged out.” You may replace the `LoggedOutResponse` contract through a container binding.

<a name="back-channel-delivery"></a>
### Back-Channel Delivery

Clients register an HTTPS `backchannel_logout_uri`. Notifications are queued after the transaction commits and contain a fresh, short-lived signed `logout_token` with the original issuer, client audience, subject and session identifier. No private keys are serialized into jobs. Deliveries have bounded time and response size, do not follow redirects, and retry connection failures, HTTP 408/429 and server errors with a limited backoff. Permanent client errors are not retried.

Set `oidc.logout_connection` and `oidc.logout_queue` to your queue settings and run a normal queue worker. Use a durable queue in production; a sync queue performs HTTP delivery during the request. Queue failures surface normally, and this is not an exactly-once delivery guarantee. Custom server-context integrations replace `BackChannelLogoutDispatcher` and its job through normal bindings; delivery must restore the saved issuer rather than sign with another server's keys.

The scheduler runs `oidc:prune` every minute to end expired participation in batches and queue logout notifications for the affected relying parties. Change `pruning.schedule` in `config/oidc.php` to choose another interval. If you disable `pruning.enabled`, run the command regularly yourself so expired sessions are removed and notifications are sent.

<a name="signing-key-retention"></a>
## Signing Key Retention

An expired ID token may still identify a live browser session during logout. Database signing keys are retained for the longer of the ID-token lifetime and that session's remaining lifetime. Refresh preserves the original session deadline; it does not extend the browser session or the ID token's short expiry. Reducing `oidc.session_lifetime` affects new sessions, while existing sessions keep their original expiry.

When using file keys, keep each rotated public key in `passport.verification_keys` until the sessions it signed for have expired, as well as any longer-lived access tokens. Account for the previous session lifetime when reducing that setting. When moving file keys to the database, use `passport:keys:import --retain-until` with a date covering those existing sessions; the command's default retention accounts for access tokens only.
