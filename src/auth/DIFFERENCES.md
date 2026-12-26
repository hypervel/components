# Differences from upstream

- Auth redirect setters configure the shared login and signed-in destinations. Component-specific redirect callbacks take precedence. Hypervel removes `RedirectIfAuthenticated::defaultRedirectUri()`. Set the shared signed-in destination with `Auth::redirectUsersTo()`, or override `redirectTo($request)` on route-specific guest middleware.
- The shipped database password broker schedules expired reset token cleanup. Configure the schedule on the broker when porting a manual `auth:clear-resets` entry.
- `Auth::routes()` is intentionally omitted because Hypervel does not integrate `laravel/ui`. Register authentication routes explicitly or use Fortify.
- Password brokers are guard-declared via `auth.guards.{guard}.passwords`; `auth.defaults.passwords` and `AUTH_PASSWORD_BROKER` do not exist, and bare `Password::` calls resolve through the current guard or throw.
- `auth.defaults.provider` does not exist; `getUserProviderName()` resolves the provider declared by a given guard, `getDefaultUserProvider()` uses the current default guard, and `createUserProvider(null)` means no provider.
- `guest:{guard}` selects the first named guard as the request's default guard on pass-through, mirroring how `auth:{guard}` selects on success.
- Password confirmation is scoped to the current guard, and each guard may define its own `password_timeout`.
- Remember cookies require a password HMAC; the legacy raw-password-hash fallback is intentionally omitted.
- `CacheTokenRepository` accepts any `Hypervel\Contracts\Cache\Repository`, because cache stores, including custom drivers, only promise that contract. Subclasses that redeclare its promoted `$cache` property must use the contract type.
- `GuardHelpers` does not supply `hasUser()`, `setUser()`, or `forgetUser()` because guard instances are shared across requests and user state must be coroutine-scoped (see https://hypervel.org/docs/authentication#adding-custom-guards).
- `Gate::guessPolicyName()` restricts guessed policy candidates for classes inside a [module](https://hypervel.org/docs/modules) to that module's namespace instead of searching parent namespaces. Explicit `guessPolicyNamesUsing()` callbacks still take precedence.
- `GuardHelpers::$provider` is typed without a default instead of starting as `null`. A guard that works without a provider leaves it unset and cannot assign `null` to it; `getProvider()` still returns `null` for that guard.
