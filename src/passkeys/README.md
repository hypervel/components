Passkeys for Hypervel
===

Documentation: https://hypervel.org/docs/fortify

## Differences From Laravel

- Passkeys use a polymorphic `user` owner relation so multiple authenticatable model classes can share the same passkeys table.
- Standalone Passkeys follows Hypervel's current default guard selected by `Auth::shouldUse()` or `auth.defaults.guard`, with optional `passkeys.guard` route-group selection for built-in standalone routes.
- The `{passkey}` route binding resolves only the authenticated owner's passkeys, so another user's passkey returns 404 instead of Laravel's 403. Routes that manage other users' passkeys should use a different parameter name.
- Passkeys omit Laravel's `relyingPartyName()` because `web-auth/webauthn-lib` deprecates non-empty relying party names.
- Passkeys include explicit orphan cleanup for polymorphic owners.
- Standalone passkey login uses the shared signed-in destination in place of `passkeys.redirect`. Use `Passkeys::redirectUsing()` for a passkey-specific destination. Passkeys also support request-aware WebAuthn relying party ID resolution via `Passkeys::resolveRelyingPartyIdUsing()`.
- Passkeys default `passkeys.relying_party_id` and `passkeys.allowed_origins` to `null` when their environment variables are unset, falling back to `app.url` (or the resolved tenant domain when Tenancy is enabled) at runtime instead of baking `app.url` into the config file.
- Passkeys keep Laravel's directly writable `$passkeyModel` static property private so worker-lifetime state remains typed and resettable. Use `usePasskeyModel()` instead.
- Passkeys omit Laravel's protected `StorePasskey::ensureCredentialIsUnique()` pre-check because the unique `credential_id` index rejects duplicates without an extra query. Override `createPasskey()` to customize duplicate handling.

Ported from: https://github.com/laravel/passkeys-server
