<?php

declare(strict_types=1);

namespace Hypervel\Fortify;

use Closure;
use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Contracts\Encryption\Encrypter as EncrypterContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Fortify\Contracts\ConfirmPasswordViewResponse;
use Hypervel\Fortify\Contracts\CreatesNewUsers;
use Hypervel\Fortify\Contracts\LoginViewResponse;
use Hypervel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Hypervel\Fortify\Contracts\RegisterViewResponse;
use Hypervel\Fortify\Contracts\RequestPasswordResetLinkViewResponse;
use Hypervel\Fortify\Contracts\ResetPasswordViewResponse;
use Hypervel\Fortify\Contracts\ResetsUserPasswords;
use Hypervel\Fortify\Contracts\TwoFactorChallengeViewResponse;
use Hypervel\Fortify\Contracts\UpdatesUserPasswords;
use Hypervel\Fortify\Contracts\UpdatesUserProfileInformation;
use Hypervel\Fortify\Contracts\VerifyEmailViewResponse;
use Hypervel\Fortify\Http\Responses\SimpleViewResponse;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Route;
use RuntimeException;

use function is_string;

class Fortify
{
    public const string PASSWORD_UPDATED = 'password-updated';

    public const string PROFILE_INFORMATION_UPDATED = 'profile-information-updated';

    public const string RECOVERY_CODES_GENERATED = 'recovery-codes-generated';

    public const string TWO_FACTOR_AUTHENTICATION_CONFIRMED = 'two-factor-authentication-confirmed';

    public const string TWO_FACTOR_AUTHENTICATION_DISABLED = 'two-factor-authentication-disabled';

    public const string TWO_FACTOR_AUTHENTICATION_ENABLED = 'two-factor-authentication-enabled';

    public const string VERIFICATION_LINK_SENT = 'verification-link-sent';

    private const bool DEFAULT_REGISTERS_ROUTES = true;

    private static ?Closure $authenticateThroughCallback = null;

    private static ?Closure $authenticateUsingCallback = null;

    private static ?Closure $confirmPasswordsUsingCallback = null;

    private static ?Closure $recoveryCodeGenerator = null;

    private static bool $registersRoutes = self::DEFAULT_REGISTERS_ROUTES;

    private static ?EncrypterContract $encrypter = null;

    /** @var array<string, Closure(Request): (null|string)> */
    private static array $redirectUsingCallbacks = [];

    /** @var null|Closure(Authenticatable): bool */
    private static ?Closure $restrictLoginUsing = null;

    /** @var null|Closure(): ?string */
    private static ?Closure $currentTenantKeyResolver = null;

    /**
     * Get the username used for authentication.
     */
    public static function username(): string
    {
        return self::config()->string('fortify.username');
    }

    /**
     * Get the name of the email address request variable / field.
     */
    public static function email(): string
    {
        return self::config()->string('fortify.email');
    }

    public static function twoFactorChallengeUrl(): ?string
    {
        return Route::has('two-factor.login') ? route('two-factor.login') : null;
    }

    /**
     * Get a completion redirect path for a specific feature.
     */
    public static function redirects(string $redirect, mixed $default = null, ?Request $request = null): string
    {
        if (isset(self::$redirectUsingCallbacks[$redirect])) {
            $request ??= self::container()->make('request');
            $resolved = (self::$redirectUsingCallbacks[$redirect])($request);

            if (is_string($resolved) && $resolved !== '') {
                return $resolved;
            }
        }

        return (string) (self::config()->nullableString("fortify.redirects.{$redirect}", null)
            ?? value($default)
            ?? AuthenticationRedirects::userDestination($request ?? self::container()->make('request')));
    }

    /**
     * Register a request-aware redirect resolver.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent response for the named Fortify redirect.
     *
     * @param null|(callable(Request): (null|string)) $callback
     */
    #[BootOnly]
    public static function redirectUsing(string $redirect, ?callable $callback): void
    {
        if ($callback === null) {
            unset(self::$redirectUsingCallbacks[$redirect]);

            return;
        }

        self::$redirectUsingCallbacks[$redirect] = Closure::fromCallable($callback);
    }

    /**
     * Register the views for Fortify using conventional names under the given namespace.
     *
     * The response bindings persist in the container for the worker lifetime and affect every subsequent request.
     */
    #[BootOnly]
    public static function viewNamespace(string $namespace): void
    {
        static::viewPrefix($namespace . '::');
    }

    /**
     * Register the views for Fortify using conventional names under the given prefix.
     *
     * The response bindings persist in the container for the worker lifetime and affect every subsequent request.
     */
    #[BootOnly]
    public static function viewPrefix(string $prefix): void
    {
        static::loginView($prefix . 'login');
        static::twoFactorChallengeView($prefix . 'two-factor-challenge');
        static::registerView($prefix . 'register');
        static::requestPasswordResetLinkView($prefix . 'forgot-password');
        static::resetPasswordView($prefix . 'reset-password');
        static::verifyEmailView($prefix . 'verify-email');
        static::confirmPasswordView($prefix . 'confirm-password');
    }

    /**
     * Specify which view should be used as the login view.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function loginView(callable|string $view): void
    {
        self::container()->singleton(LoginViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the two factor authentication challenge view.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function twoFactorChallengeView(callable|string $view): void
    {
        self::container()->singleton(TwoFactorChallengeViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the new password view.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function resetPasswordView(callable|string $view): void
    {
        self::container()->singleton(ResetPasswordViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the registration view.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function registerView(callable|string $view): void
    {
        self::container()->singleton(RegisterViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the email verification prompt.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function verifyEmailView(callable|string $view): void
    {
        self::container()->singleton(VerifyEmailViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the password confirmation prompt.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function confirmPasswordView(callable|string $view): void
    {
        self::container()->singleton(ConfirmPasswordViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Specify which view should be used as the request password reset link view.
     *
     * The response binding persists in the container for the worker lifetime and affects every subsequent request.
     */
    #[BootOnly]
    public static function requestPasswordResetLinkView(callable|string $view): void
    {
        self::container()->singleton(RequestPasswordResetLinkViewResponse::class, static fn (): SimpleViewResponse => new SimpleViewResponse($view));
    }

    /**
     * Register a callback that is responsible for building the authentication pipeline array.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent login request.
     */
    #[BootOnly]
    public static function loginThrough(callable $callback): void
    {
        static::authenticateThrough($callback);
    }

    /**
     * Register a callback that is responsible for building the authentication pipeline array.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent login request.
     */
    #[BootOnly]
    public static function authenticateThrough(callable $callback): void
    {
        self::$authenticateThroughCallback = Closure::fromCallable($callback);
    }

    /**
     * Get the configured authentication pipeline callback.
     */
    public static function authenticateThroughCallback(): ?Closure
    {
        return self::$authenticateThroughCallback;
    }

    /**
     * Register a callback that is responsible for validating incoming authentication credentials.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent login request.
     */
    #[BootOnly]
    public static function authenticateUsing(callable $callback): void
    {
        self::$authenticateUsingCallback = Closure::fromCallable($callback);
    }

    /**
     * Get the configured credential authentication callback.
     */
    public static function authenticateUsingCallback(): ?Closure
    {
        return self::$authenticateUsingCallback;
    }

    /**
     * Register an internal callback to restrict authenticated users before establishing a session.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent authentication flow.
     *
     * @internal
     *
     * @param null|(Closure(Authenticatable): bool) $callback
     */
    #[BootOnly]
    public static function restrictLoginUsing(?Closure $callback): void
    {
        self::$restrictLoginUsing = $callback;
    }

    /**
     * Determine if an internal login restriction callback is registered.
     */
    public static function hasLoginRestriction(): bool
    {
        return self::$restrictLoginUsing instanceof Closure;
    }

    /**
     * Determine if the authenticated user is allowed to establish a session in the current context.
     */
    public static function allowsLogin(Authenticatable $user): bool
    {
        return ! self::$restrictLoginUsing instanceof Closure
            || (self::$restrictLoginUsing)($user);
    }

    /**
     * Register an internal callback to resolve the current tenant key for two-factor challenges.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent two-factor challenge.
     *
     * @internal
     *
     * @param null|(Closure(): ?string) $callback
     */
    #[BootOnly]
    public static function resolveCurrentTenantKeyUsing(?Closure $callback): void
    {
        self::$currentTenantKeyResolver = $callback;
    }

    /**
     * Resolve the current tenant key for two-factor challenge scoping.
     */
    public static function currentTenantKey(): ?string
    {
        return self::$currentTenantKeyResolver instanceof Closure
            ? (self::$currentTenantKeyResolver)()
            : null;
    }

    /**
     * Register a class / callback that should be used to redirect users for two factor authentication.
     *
     * The scoped binding configuration persists for the worker lifetime and affects future requests.
     */
    #[BootOnly]
    public static function redirectUserForTwoFactorAuthenticationUsing(callable|string $callback): void
    {
        self::container()->scoped(RedirectsIfTwoFactorAuthenticatable::class, self::bindingConcrete($callback));
    }

    /**
     * Register a callback that is responsible for confirming existing user passwords as valid.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent password confirmation request.
     */
    #[BootOnly]
    public static function confirmPasswordsUsing(callable $callback): void
    {
        self::$confirmPasswordsUsingCallback = Closure::fromCallable($callback);
    }

    /**
     * Get the configured password confirmation callback.
     */
    public static function confirmPasswordsUsingCallback(): ?Closure
    {
        return self::$confirmPasswordsUsingCallback;
    }

    /**
     * Register a class / callback that should be used to create new users.
     *
     * The binding persists in the container for the worker lifetime and affects every subsequent registration request.
     */
    #[BootOnly]
    public static function createUsersUsing(callable|string $callback): void
    {
        self::container()->singleton(CreatesNewUsers::class, self::bindingConcrete($callback));
    }

    /**
     * Register a class / callback that should be used to update user profile information.
     *
     * The binding persists in the container for the worker lifetime and affects every subsequent profile update request.
     */
    #[BootOnly]
    public static function updateUserProfileInformationUsing(callable|string $callback): void
    {
        self::container()->singleton(UpdatesUserProfileInformation::class, self::bindingConcrete($callback));
    }

    /**
     * Register a class / callback that should be used to update user passwords.
     *
     * The binding persists in the container for the worker lifetime and affects every subsequent password update request.
     */
    #[BootOnly]
    public static function updateUserPasswordsUsing(callable|string $callback): void
    {
        self::container()->singleton(UpdatesUserPasswords::class, self::bindingConcrete($callback));
    }

    /**
     * Register a class / callback that should be used to reset user passwords.
     *
     * The binding persists in the container for the worker lifetime and affects every subsequent password reset request.
     */
    #[BootOnly]
    public static function resetUserPasswordsUsing(callable|string $callback): void
    {
        self::container()->singleton(ResetsUserPasswords::class, self::bindingConcrete($callback));
    }

    /**
     * Register a callback that should be used to generate recovery codes.
     *
     * The callback persists in static state for the worker lifetime and affects every subsequent recovery code generation.
     */
    #[BootOnly]
    public static function generateRecoveryCodesUsing(callable $callback): void
    {
        self::$recoveryCodeGenerator = Closure::fromCallable($callback);
    }

    /**
     * Get the configured recovery code generator.
     */
    public static function recoveryCodeGenerator(): ?Closure
    {
        return self::$recoveryCodeGenerator;
    }

    /**
     * Determine if Fortify is confirming two factor authentication configurations.
     */
    public static function confirmsTwoFactorAuthentication(): bool
    {
        return Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
    }

    /**
     * Set the encrypter instance that will be used to encrypt attributes.
     *
     * The encrypter persists in static state for the worker lifetime and affects every subsequent encrypted Fortify attribute.
     */
    #[BootOnly]
    public static function encryptUsing(?EncrypterContract $encrypter): static
    {
        self::$encrypter = $encrypter;

        return new static;
    }

    /**
     * Get the current encrypter being used by Fortify models.
     */
    public static function currentEncrypter(): EncrypterContract
    {
        return self::$encrypter ?? Model::currentEncrypter();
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

    /**
     * Get the current stateful authentication guard.
     */
    public static function guard(): StatefulGuard
    {
        $guard = self::container()
            ->make(AuthFactory::class)
            ->guard(null);

        if (! $guard instanceof StatefulGuard) {
            throw new RuntimeException('Fortify requires a stateful authentication guard.');
        }

        return $guard;
    }

    /**
     * Determine if Fortify routes should be registered.
     */
    public static function shouldRegisterRoutes(): bool
    {
        return self::$registersRoutes;
    }

    /**
     * Configure Fortify to not register its routes.
     *
     * The route registration flag persists in static state for the worker lifetime and affects route bootstrapping.
     */
    #[BootOnly]
    public static function ignoreRoutes(): static
    {
        self::$registersRoutes = false;

        return new static;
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
     * Normalize a public binding callback into a container concrete.
     */
    private static function bindingConcrete(callable|string $callback): Closure|string
    {
        return is_string($callback) ? $callback : Closure::fromCallable($callback);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$authenticateThroughCallback = null;
        self::$authenticateUsingCallback = null;
        self::$confirmPasswordsUsingCallback = null;
        self::$recoveryCodeGenerator = null;
        self::$registersRoutes = self::DEFAULT_REGISTERS_ROUTES;
        self::$encrypter = null;
        self::$redirectUsingCallbacks = [];
        self::$restrictLoginUsing = null;
        self::$currentTenantKeyResolver = null;
    }
}
