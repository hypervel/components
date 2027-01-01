<?php

declare(strict_types=1);

namespace Hypervel\Passkeys;

use Closure;
use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Auth\GuardKey;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Http\Request;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Support\Attributes\BootOnly;
use RuntimeException;

use function is_iterable;
use function is_string;
use function parse_url;

class Passkeys
{
    public const int DEFAULT_TIMEOUT = 60_000;

    private const string DEFAULT_PASSKEY_MODEL = Passkey::class;

    private const bool DEFAULT_REGISTERS_ROUTES = true;

    /** @var class-string<Passkey> */
    private static string $passkeyModel = self::DEFAULT_PASSKEY_MODEL;

    private static bool $registersRoutes = self::DEFAULT_REGISTERS_ROUTES;

    /** @var null|Closure(Request, PasskeyUser, Passkey): bool */
    private static ?Closure $authorizeLoginUsing = null;

    /** @var null|Closure(Request, PasskeyUser, Passkey): bool */
    private static ?Closure $restrictLoginUsing = null;

    /** @var null|Closure(Request): string */
    private static ?Closure $relyingPartyIdResolver = null;

    /** @var null|Closure(Request): ?string */
    private static ?Closure $defaultRelyingPartyIdResolver = null;

    /** @var null|Closure(): iterable<int, string> */
    private static ?Closure $allowedOriginsUsing = null;

    /** @var null|Closure(Request): ?list<string> */
    private static ?Closure $defaultAllowedOriginsResolver = null;

    /** @var null|Closure(Request): (null|string) */
    private static ?Closure $redirectUsingCallback = null;

    /**
     * Get the relying party ID.
     */
    public static function relyingPartyId(): string
    {
        $request = RequestContext::getOrNull();

        if (self::$relyingPartyIdResolver instanceof Closure && $request instanceof Request) {
            $relyingPartyId = (self::$relyingPartyIdResolver)($request);

            if (! is_string($relyingPartyId) || $relyingPartyId === '') {
                throw new RuntimeException("Passkey relying party ID resolver returned no value for host [{$request->getHost()}].");
            }

            return $relyingPartyId;
        }

        $configured = self::config()->nullableString('passkeys.relying_party_id');

        if ($configured !== null) {
            if ($configured === '') {
                throw new RuntimeException('Passkey relying party ID must not be empty.');
            }

            return $configured;
        }

        if (self::$defaultRelyingPartyIdResolver instanceof Closure && $request instanceof Request) {
            $resolved = (self::$defaultRelyingPartyIdResolver)($request);

            if ($resolved !== null) {
                if ($resolved === '') {
                    throw new RuntimeException("Passkey relying party ID resolver returned no value for host [{$request->getHost()}].");
                }

                return $resolved;
            }
        }

        $appUrl = self::config()->nullableString('app.url');
        $relyingPartyId = $appUrl === null ? null : parse_url($appUrl, PHP_URL_HOST);

        if (! is_string($relyingPartyId) || $relyingPartyId === '') {
            throw new RuntimeException('Passkey relying party ID must not be empty.');
        }

        return $relyingPartyId;
    }

    // Intentionally omitted: web-auth/webauthn-lib 5.3 deprecates a non-empty RP name.

    /**
     * Register a callback to resolve the WebAuthn relying party ID for the current request.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent WebAuthn ceremony.
     *
     * @param null|(callable(Request): string) $callback
     */
    #[BootOnly]
    public static function resolveRelyingPartyIdUsing(?callable $callback): void
    {
        self::$relyingPartyIdResolver = $callback === null
            ? null
            : Closure::fromCallable($callback);
    }

    /**
     * Register an internal fallback callback to resolve the relying party ID when unconfigured.
     *
     * The callback persists in static state for the worker lifetime and applies only when neither
     * resolveRelyingPartyIdUsing() nor explicit passkeys.relying_party_id config is set.
     *
     * @internal
     *
     * @param null|(Closure(Request): ?string) $callback
     */
    #[BootOnly]
    public static function resolveDefaultRelyingPartyIdUsing(?Closure $callback): void
    {
        self::$defaultRelyingPartyIdResolver = $callback;
    }

    /**
     * Get the origins allowed to complete WebAuthn ceremonies.
     *
     * @return list<string>
     */
    public static function allowedOrigins(): array
    {
        $request = RequestContext::getOrNull();

        if (self::$allowedOriginsUsing instanceof Closure) {
            $origins = self::filterOrigins((self::$allowedOriginsUsing)());

            if ($origins === []) {
                throw new RuntimeException(
                    $request instanceof Request
                        ? "Passkey allowed origins resolver returned no values for host [{$request->getHost()}]."
                        : 'At least one passkey allowed origin must be configured.'
                );
            }

            return $origins;
        }

        $configured = self::config()->nullableArray('passkeys.allowed_origins');

        if ($configured !== null) {
            $origins = self::filterOrigins($configured);

            if ($origins === []) {
                throw new RuntimeException('At least one passkey allowed origin must be configured.');
            }

            return $origins;
        }

        if (self::$defaultAllowedOriginsResolver instanceof Closure && $request instanceof Request) {
            $resolved = (self::$defaultAllowedOriginsResolver)($request);

            if ($resolved !== null) {
                $origins = self::filterOrigins($resolved);

                if ($origins === []) {
                    throw new RuntimeException("Passkey allowed origins resolver returned no values for host [{$request->getHost()}].");
                }

                return $origins;
            }
        }

        $appUrl = self::config()->nullableString('app.url');
        $origins = $appUrl === null || $appUrl === '' ? [] : [$appUrl];

        if ($origins === []) {
            throw new RuntimeException('At least one passkey allowed origin must be configured.');
        }

        return $origins;
    }

    /**
     * Override the configured origins for passkey ceremonies.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent WebAuthn ceremony.
     *
     * @param null|(callable(): iterable<int, string>) $callback
     */
    #[BootOnly]
    public static function allowedOriginsUsing(?callable $callback): void
    {
        self::$allowedOriginsUsing = $callback === null
            ? null
            : Closure::fromCallable($callback);
    }

    /**
     * Register an internal fallback callback to resolve allowed origins when unconfigured.
     *
     * The callback persists in static state for the worker lifetime and applies only when neither
     * allowedOriginsUsing() nor explicit passkeys.allowed_origins config is set.
     *
     * @internal
     *
     * @param null|(Closure(Request): ?list<string>) $callback
     */
    #[BootOnly]
    public static function resolveDefaultAllowedOriginsUsing(?Closure $callback): void
    {
        self::$defaultAllowedOriginsResolver = $callback;
    }

    /**
     * Determine if allowed origins are resolved dynamically rather than from static configuration.
     */
    public static function hasDynamicAllowedOrigins(): bool
    {
        if (self::$allowedOriginsUsing instanceof Closure) {
            return true;
        }

        return RequestContext::has()
            && self::$defaultAllowedOriginsResolver instanceof Closure
            && self::config()->nullableArray('passkeys.allowed_origins', null) === null;
    }

    /**
     * Get the WebAuthn timeout in milliseconds.
     *
     * @return positive-int
     */
    public static function timeout(): int
    {
        $timeout = self::config()->integer('passkeys.timeout', self::DEFAULT_TIMEOUT);

        if ($timeout < 1) {
            throw new RuntimeException('Passkey timeout must be a positive integer.');
        }

        return $timeout;
    }

    /**
     * Get the passkey model class name.
     *
     * @return class-string<Passkey>
     */
    public static function passkeyModel(): string
    {
        return self::$passkeyModel;
    }

    /**
     * Set the passkey model class name.
     *
     * The model class persists in static state for the worker lifetime and affects every subsequent passkey query.
     *
     * @param class-string<Passkey> $model
     */
    #[BootOnly]
    public static function usePasskeyModel(string $model): void
    {
        self::$passkeyModel = $model;
    }

    // Intentionally omitted: Hypervel uses polymorphic passkey owners instead of a global user model.

    /**
     * Register a callback to authorize passkey logins before login.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent passkey login.
     *
     * @param null|(callable(Request, PasskeyUser, Passkey): bool) $callback
     */
    #[BootOnly]
    public static function authorizeLoginUsing(?callable $callback): void
    {
        self::$authorizeLoginUsing = $callback !== null
            ? Closure::fromCallable($callback)
            : null;
    }

    /**
     * Register an internal callback to restrict passkey logins after application authorization.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent passkey login.
     *
     * @internal
     *
     * @param null|(Closure(Request, PasskeyUser, Passkey): bool) $callback
     */
    #[BootOnly]
    public static function restrictLoginUsing(?Closure $callback): void
    {
        self::$restrictLoginUsing = $callback;
    }

    /**
     * Determine if a passkey-verified user should be allowed to log in.
     */
    public static function allowsLogin(Request $request, Passkey $passkey): bool
    {
        $user = $passkey->user;

        if (! $user instanceof PasskeyUser) {
            return false;
        }

        if (
            self::$authorizeLoginUsing instanceof Closure
            && ! (bool) (self::$authorizeLoginUsing)($request, $user, $passkey)
        ) {
            return false;
        }

        if (
            self::$restrictLoginUsing instanceof Closure
            && ! (self::$restrictLoginUsing)($request, $user, $passkey)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Register a callback to resolve the successful login redirect path.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent successful passkey login response.
     *
     * @param null|(callable(Request): (null|string)) $callback
     */
    #[BootOnly]
    public static function redirectUsing(?callable $callback): void
    {
        self::$redirectUsingCallback = $callback === null
            ? null
            : Closure::fromCallable($callback);
    }

    /**
     * Resolve the successful login redirect path for this request.
     */
    public static function redirectTo(Request $request): string
    {
        if (self::$redirectUsingCallback instanceof Closure) {
            $redirect = (self::$redirectUsingCallback)($request);

            if (is_string($redirect) && $redirect !== '') {
                return $redirect;
            }
        }

        return AuthenticationRedirects::userDestination($request);
    }

    /**
     * Get the current authentication guard name.
     */
    public static function guardName(): string
    {
        return self::container()
            ->make(AuthFactory::class)
            ->getDefaultDriver();
    }

    /** @internal */
    public static function registrationOptionsKey(): string
    {
        return 'passkey.registration_options_' . GuardKey::segment(self::guardName());
    }

    /** @internal */
    public static function verificationOptionsKey(): string
    {
        return 'passkey.verification_options_' . GuardKey::segment(self::guardName());
    }

    /**
     * Get the current stateful authentication guard.
     */
    public static function guard(): StatefulGuard
    {
        $guard = self::container()
            ->make(AuthFactory::class)
            ->guard(null);

        if (! $guard instanceof StatefulGuard) {
            throw new RuntimeException('Passkeys requires a stateful authentication guard.');
        }

        return $guard;
    }

    /**
     * Determine if Passkeys routes should be registered.
     */
    public static function shouldRegisterRoutes(): bool
    {
        return self::$registersRoutes;
    }

    /**
     * Configure Passkeys to not register its routes.
     *
     * The route registration flag persists in static state for the worker lifetime and affects route bootstrapping.
     */
    #[BootOnly]
    public static function ignoreRoutes(): void
    {
        self::$registersRoutes = false;
    }

    /**
     * Get the path to the package's migrations.
     */
    public static function migrationPath(): string
    {
        return __DIR__ . '/../database/migrations';
    }

    /**
     * Get the configured user handle secret.
     */
    public static function userHandleSecret(): string
    {
        $secret = self::config()->nullableString('passkeys.user_handle_secret');

        if ($secret === null || $secret === '') {
            throw new RuntimeException('Passkey user handle secret must not be empty.');
        }

        return $secret;
    }

    /**
     * Get the config repository.
     */
    private static function config(): Config
    {
        return self::container()->make(Config::class);
    }

    /**
     * Get the container instance.
     */
    private static function container(): Container
    {
        return Container::getInstance();
    }

    /**
     * Normalize an origin list to non-empty strings.
     *
     * @return list<string>
     */
    private static function filterOrigins(mixed $origins): array
    {
        if (! is_iterable($origins)) {
            return [];
        }

        $filtered = [];

        foreach ($origins as $origin) {
            if (is_string($origin) && $origin !== '') {
                $filtered[] = $origin;
            }
        }

        return $filtered;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$passkeyModel = self::DEFAULT_PASSKEY_MODEL;
        self::$registersRoutes = self::DEFAULT_REGISTERS_ROUTES;
        self::$authorizeLoginUsing = null;
        self::$restrictLoginUsing = null;
        self::$relyingPartyIdResolver = null;
        self::$defaultRelyingPartyIdResolver = null;
        self::$allowedOriginsUsing = null;
        self::$defaultAllowedOriginsResolver = null;
        self::$redirectUsingCallback = null;
    }
}
