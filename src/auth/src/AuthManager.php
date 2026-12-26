<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Factory as FactoryContract;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Container\Container;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\RebindsCallbacksToSelf;
use InvalidArgumentException;
use ReflectionException;
use RuntimeException;
use SensitiveParameter;
use UnitEnum;

use function array_unique;
use function array_values;
use function count;
use function Hypervel\Support\enum_value;
use function is_null;
use function method_exists;
use function ucfirst;

/**
 * @mixin Guard
 * @mixin StatefulGuard
 */
class AuthManager implements FactoryContract
{
    use CreatesUserProviders;
    use RebindsCallbacksToSelf;

    /**
     * Context key for the default guard override.
     */
    public const string DEFAULT_GUARD_CONTEXT_KEY = '__auth.defaults.guard';

    /**
     * Context key for the user resolver callback override.
     */
    protected const string RESOLVER_CONTEXT_KEY = '__auth.resolver';

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The array of created "drivers".
     *
     * @var array<array-key, Guard|StatefulGuard>
     */
    protected array $guards = [];

    /**
     * The user resolver shared by various services.
     *
     * Determines the default user for Gate, Request, and the Authenticatable contract.
     */
    protected Closure $userResolver;

    /**
     * Create a new Auth manager instance.
     */
    public function __construct(
        protected Container $app,
    ) {
        $this->userResolver = fn ($guard = null) => $this->guard($guard)->user();
    }

    /**
     * Attempt to get the guard from the local cache.
     */
    public function guard(UnitEnum|string|null $name = null): Guard|StatefulGuard
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        return $this->guards[$name] ??= $this->resolve($name);
    }

    /**
     * Resolve the given guard.
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(string $name): Guard|StatefulGuard
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Auth guard [{$name}] is not defined.");
        }

        if (isset($this->customCreators[$config['driver']])) {
            return $this->callCustomCreator($name, $config);
        }

        $driverMethod = 'create' . ucfirst($config['driver']) . 'Driver';

        if (method_exists($this, $driverMethod)) {
            return $this->{$driverMethod}($name, $config);
        }

        throw new InvalidArgumentException(
            "Auth driver [{$config['driver']}] for guard [{$name}] is not defined."
        );
    }

    /**
     * Call a custom driver creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(string $name, array $config): mixed
    {
        return $this->customCreators[$config['driver']]($this->app, $name, $config);
    }

    /**
     * Create a session based authentication guard.
     *
     * @param array<string, mixed> $config
     */
    public function createSessionDriver(string $name, array $config): SessionGuard
    {
        $repository = $this->app->make('config');

        $guard = new SessionGuard(
            $name,
            $this->createUserProvider($config['provider']) ?? throw new InvalidArgumentException("Authentication user provider [{$config['provider']}] is not defined."),
            $this->app->make('session.store'),
            $this->app,
            rehashOnLogin: $repository->boolean('hashing.rehash_on_login'),
            timeboxDuration: $repository->integer('auth.timebox_duration'),
            hashKey: $repository->nullableString('app.key'),
        );

        // When using the remember me functionality of the authentication services we
        // will need to be set the encryption instance of the guard, which allows
        // secure, encrypted cookie values to get generated for those cookies.
        $guard->setCookieJar($this->app->make('cookie'));

        $guard->setDispatcher($this->app->make('events'));

        if (isset($config['remember'])) {
            $guard->setRememberDuration($config['remember']);
        }

        return $guard;
    }

    /**
     * Create a token based authentication guard.
     *
     * @param array<string, mixed> $config
     */
    public function createTokenDriver(string $name, array $config): TokenGuard
    {
        // The token guard implements a basic API token based guard implementation
        // that takes an API token field from the request and matches it to the
        // user in the database or another persistence layer where users are.
        // Keep the public factory defaults aligned with TokenGuard's constructor.
        return new TokenGuard(
            $name,
            $this->createUserProvider($config['provider']) ?? throw new InvalidArgumentException("Authentication user provider [{$config['provider']}] is not defined."),
            $this->app,
            $config['input_key'] ?? 'api_token',
            $config['storage_key'] ?? 'api_token',
            $config['hash'] ?? false,
        );
    }

    /**
     * Get the guard configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        return $this->app->make('config')->nullableArray("auth.guards.{$name}", null);
    }

    /**
     * Get the default authentication driver name.
     *
     * In Swoole, the default guard can be overridden per-request via Context
     * (e.g. when middleware calls shouldUse()), falling back to config.
     */
    public function getDefaultDriver(): string
    {
        return CoroutineContext::get(self::DEFAULT_GUARD_CONTEXT_KEY)
            ?? $this->app->make('config')->string('auth.defaults.guard');
    }

    /**
     * Set the default guard driver the factory should serve.
     */
    public function shouldUse(UnitEnum|string|null $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        $this->setDefaultDriver($name);

        $this->resolveUsersUsing(fn ($name = null) => $this->guard($name)->user());
    }

    /**
     * Set the default authentication driver name.
     *
     * Uses coroutine Context so one request's override doesn't affect others.
     */
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        CoroutineContext::set(self::DEFAULT_GUARD_CONTEXT_KEY, $name);
    }

    /**
     * Register a new callback based request guard.
     *
     * The guard creator persists in the singleton's customCreators array for
     * the worker lifetime and applies to every subsequent guard resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function viaRequest(string $driver, callable $callback): static
    {
        return $this->extend($driver, function (Container $app, string $name, array $config) use ($callback): RequestGuard {
            return new RequestGuard($name, $callback, $app, $this->createUserProvider($config['provider'] ?? null));
        });
    }

    /**
     * Get the user resolver callback.
     *
     * Checks coroutine Context first for per-request overrides, then falls
     * back to the process-global default resolver.
     */
    public function userResolver(): Closure
    {
        if ($resolver = CoroutineContext::get(self::RESOLVER_CONTEXT_KEY)) {
            return $resolver;
        }

        return $this->userResolver;
    }

    /**
     * Set the callback to be used to resolve users.
     *
     * Uses coroutine Context so one request's override doesn't affect others.
     *
     * @return $this
     */
    public function resolveUsersUsing(Closure $userResolver): static
    {
        CoroutineContext::set(self::RESOLVER_CONTEXT_KEY, $userResolver);

        return $this;
    }

    /**
     * Clear the cached user for the given identifier.
     *
     * Uses the specified guard's existing provider instance to avoid
     * creating throwaway provider objects. If the guard's provider is
     * not an EloquentUserProvider, or caching is disabled, this is a no-op.
     */
    public function clearUserCache(mixed $identifier, UnitEnum|string|null $guard = null): void
    {
        if ($guard instanceof UnitEnum) {
            $guard = (string) enum_value($guard);
        }

        $provider = $this->guard($guard)->getProvider();

        if ($provider instanceof EloquentUserProvider) {
            $provider->clearUserCache($identifier);
        }
    }

    /**
     * Set the shared login destination for the worker lifetime.
     *
     * Pass null to disable guest redirects.
     *
     * @return $this
     */
    #[BootOnly]
    public function redirectGuestsTo(callable|string|null $redirect): static
    {
        AuthenticationRedirects::redirectGuestsTo($redirect);

        return $this;
    }

    /**
     * Set the shared signed-in destination for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function redirectUsersTo(callable|string $redirect): static
    {
        AuthenticationRedirects::redirectUsersTo($redirect);

        return $this;
    }

    /**
     * Configure the shared login and signed-in destinations for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function redirectTo(callable|string|null $guests = null, callable|string|null $users = null): static
    {
        AuthenticationRedirects::redirectTo(guests: $guests, users: $users);

        return $this;
    }

    /**
     * Register a custom driver creator Closure.
     *
     * Anonymous closures run in this manager's class scope; non-static closures
     * also receive the manager as $this.
     *
     * The callback persists in the singleton's customCreators array for the
     * worker lifetime and applies to every subsequent guard resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback): static
    {
        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $e) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $e);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Register a custom provider creator Closure.
     *
     * The callback persists in the singleton's customProviderCreators array for
     * the worker lifetime and applies to every subsequent user provider
     * resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function provider(string $name, Closure $callback): static
    {
        $this->customProviderCreators[$name] = $callback;

        return $this;
    }

    /**
     * Determine if any guards have already been resolved.
     */
    public function hasResolvedGuards(): bool
    {
        return count($this->guards) > 0;
    }

    /**
     * Forget all of the resolved guard instances.
     *
     * Clears the singleton's guard cache; concurrent coroutines may
     * already hold references to the prior guard instances (each holding
     * its own coroutine-scoped state) that next resolution will not
     * share.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetGuards(): static
    {
        $this->guards = [];

        return $this;
    }

    /**
     * Get all of the created guard instances.
     *
     * @return array<array-key, Guard|StatefulGuard>
     */
    public function getGuards(): array
    {
        return $this->guards;
    }

    /**
     * Get durable authentication Context keys for resolved guards.
     *
     * @return array<int, string>
     */
    public function getAuthContextKeys(): array
    {
        $keys = [];

        foreach ($this->guards as $guard) {
            if (! method_exists($guard, 'getAuthContextKeys')) {
                continue;
            }

            $keys = [
                ...$keys,
                ...$guard->getAuthContextKeys(),
            ];
        }

        return array_values(array_unique($keys));
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's container reference; per-request use races
     * across coroutines and breaks every concurrent request's auth
     * resolution.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Container $app): static
    {
        $this->app = $app;

        return $this;
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        return $this->guard()->{$method}(...$parameters);
    }
}
