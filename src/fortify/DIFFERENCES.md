# Differences from upstream

- Fortify follows Hypervel's current default guard selected by `Auth::shouldUse()` or `auth.defaults.guard`, with optional `fortify.guard` route-group selection for built-in routes.
- Fortify uses the password reset broker declared by the selected guard's `passwords` key instead of using a separate Fortify broker setting.
- Fortify integrates with the standalone `hypervel/passkeys` package and keeps passkeys polymorphic across authenticatable model classes.
- Fortify defaults `fortify.passkeys.relying_party_id` and `fortify.passkeys.allowed_origins` to `null` when their environment variables are unset and forwards them onto `passkeys.*` only when non-null, so unset Fortify defaults preserve explicit `passkeys.*` settings and let Passkeys resolve `app.url` (or tenant domains) at runtime.
- Fortify uses the shared signed-in destination in place of `fortify.home`. Individual actions may override it with a configured path or a request-aware `Fortify::redirectUsing()` callback.
- Fortify throttles two-factor challenge submissions by default.
- Fortify scopes default login, email verification, and password confirmation throttling per guard (login uses `guard|user:id|ip` for resolved users and `guard|username:value|ip` otherwise; email verification and password confirmation default to the separate `fortify.verification` and `fortify.confirm-password` named limiters).
- Fortify password confirmation follows the current guard: guard-scoped session key, optional per-guard `password_timeout`, and the confirmed-password status endpoint uses the same resolution. This also unifies Laravel's mismatched 900/10800 fallback defaults.
- Fortify's two-factor provider uses OTPHP instead of Google2FA, generates 32-character secrets by default, and propagates replay-cache exceptions instead of accepting a matching code when the check fails.
- Two-factor user models implement the `TwoFactorAuthenticationUser` contract as well as using the `TwoFactorAuthenticatable` trait. Recovery codes are consumed atomically through the user's `consumeRecoveryCode()` method; `TwoFactorLoginRequest::validRecoveryCode()` only checks a code and leaves the login challenge in the session.
- Signing in checks the password, or runs the `Fortify::authenticateUsing()` callback, once. `RedirectIfTwoFactorAuthenticatable` looks the user up first and only checks the password itself when the user has two-factor authentication enabled, so its protected `validateCredentials()` method receives that user and returns nothing. A callback's user is passed on to `AttemptToAuthenticate` and no longer has to be an Eloquent model.
- Fortify omits Laravel's deprecated `Rules\Password`.
- Fortify keeps Laravel's directly writable static configuration properties private so worker-lifetime state remains typed and resettable. Use `authenticateThrough()`, `authenticateUsing()`, `confirmPasswordsUsing()`, `generateRecoveryCodesUsing()`, `encryptUsing()`, and `ignoreRoutes()` instead.
