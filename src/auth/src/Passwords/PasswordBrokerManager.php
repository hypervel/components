<?php

declare(strict_types=1);

namespace Hypervel\Auth\Passwords;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Factory as AuthFactoryContract;
use Hypervel\Contracts\Auth\PasswordBroker as PasswordBrokerContract;
use Hypervel\Contracts\Auth\PasswordBrokerFactory as FactoryContract;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;
use SensitiveParameter;
use UnitEnum;

use function base64_decode;
use function Hypervel\Support\enum_value;
use function is_null;
use function max;
use function str_starts_with;
use function substr;

/**
 * @mixin PasswordBrokerContract
 */
class PasswordBrokerManager implements FactoryContract
{
    public const int DEFAULT_EXPIRE_MINUTES = 60;

    /**
     * The coroutine context key holding the per-request default broker override.
     */
    public const string DEFAULT_BROKER_CONTEXT_KEY = '__auth.passwords.default_broker';

    /**
     * The array of created "drivers".
     *
     * @var array<array-key, PasswordBrokerContract>
     */
    protected array $brokers = [];

    /**
     * Create a new PasswordBroker manager instance.
     */
    public function __construct(
        protected Container $app,
    ) {
    }

    /**
     * Attempt to get the broker from the local cache.
     */
    public function broker(UnitEnum|string|null $name = null): PasswordBrokerContract
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        return $this->brokers[$name] ??= $this->resolve($name);
    }

    /**
     * Resolve the given broker.
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(string $name): PasswordBrokerContract
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Password resetter [{$name}] is not defined.");
        }

        // The password broker uses a token repository to validate tokens and send user
        // password e-mails, as well as validating that password reset process as an
        // aggregate service of sorts providing a convenient interface for resets.
        return new PasswordBroker(
            $this->createTokenRepository($config),
            $this->app->make('auth')->createUserProvider($config['provider']) ?? throw new InvalidArgumentException("Authentication user provider [{$config['provider']}] is not defined."),
            $name,
            $this->app->bound('events') ? $this->app->make('events') : null,
            timeboxDuration: $this->app->make('config')->integer('auth.timebox_duration'),
        );
    }

    /**
     * Create a token repository instance based on the given configuration.
     *
     * @param array<string, mixed> $config
     */
    protected function createTokenRepository(array $config): TokenRepositoryInterface
    {
        // Fail fast: a missing app key must not silently hash reset tokens with an empty key.
        $key = $this->app->make('config')->string('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }

        $expire = $config['expire'] ?? self::DEFAULT_EXPIRE_MINUTES;
        $throttle = $config['throttle'] ?? 0;

        return match ($config['driver']) {
            'cache' => new CacheTokenRepository(
                $this->app->make('cache')->store($config['store'] ?? null),
                $this->app->make('hash'),
                $key,
                $expire * 60,
                $throttle,
            ),
            'database' => new DatabaseTokenRepository(
                $this->app->make('db'),
                $this->app->make('hash'),
                $config['table'],
                $key,
                $expire * 60,
                $throttle,
                $config['connection'] ?? null,
                $this->cleanupAgeFor($config),
            ),
            default => throw new InvalidArgumentException(
                "Password resetter driver [{$config['driver']}] is not defined."
            ),
        };
    }

    /**
     * Get the cleanup age in seconds for the broker's token table.
     *
     * Match by table name because a broker without a fixed connection uses the current
     * coroutine's default connection and can share another broker's token rows.
     *
     * @param array<string, mixed> $broker
     */
    protected function cleanupAgeFor(array $broker): int
    {
        $config = $this->app->make('config');
        $minutes = $broker['expire'] ?? self::DEFAULT_EXPIRE_MINUTES;

        foreach ($config->array('auth.passwords') as $other) {
            if (($other['driver'] ?? null) === 'database' && $other['table'] === $broker['table']) {
                $minutes = max($minutes, $other['expire'] ?? self::DEFAULT_EXPIRE_MINUTES);
            }
        }

        return $minutes * 60;
    }

    /**
     * Get the password broker configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        return $this->app->make('config')->nullableArray("auth.passwords.{$name}", null);
    }

    /**
     * Resolve the password broker name declared by the given guard.
     *
     * @throws InvalidArgumentException
     */
    public function resolveBrokerNameForGuard(UnitEnum|string $guard): ?string
    {
        if ($guard instanceof UnitEnum) {
            $guard = (string) enum_value($guard);
        }

        $config = $this->app->make('config');
        $key = "auth.guards.{$guard}.passwords";

        $name = $config->nullableString($key, null);

        return $name !== '' ? $name : null;
    }

    /**
     * Get the default password broker name.
     *
     * Resolves the coroutine-scoped override first, then the broker declared
     * by the current default guard's "passwords" key.
     *
     * @throws InvalidArgumentException when the current default guard does not declare a broker
     */
    public function getDefaultDriver(): string
    {
        $name = CoroutineContext::get(self::DEFAULT_BROKER_CONTEXT_KEY);

        if ($name !== null) {
            return $name;
        }

        $guard = $this->app->make(AuthFactoryContract::class)->getDefaultDriver();

        if (($name = $this->resolveBrokerNameForGuard($guard)) !== null) {
            return $name;
        }

        throw new InvalidArgumentException(
            "Auth guard [{$guard}] does not declare a passwords broker. Set auth.guards.{$guard}.passwords."
        );
    }

    /**
     * Set the default password broker name.
     *
     * Uses coroutine Context so one request's override doesn't affect others.
     */
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        CoroutineContext::set(self::DEFAULT_BROKER_CONTEXT_KEY, $name);
    }

    /**
     * Refresh the event dispatcher on resolved brokers.
     *
     * Replaces the dispatcher on every resolved concrete broker for the worker
     * lifetime; per-request use races across coroutines. Reached by
     * Event::fake() / Event::fakeFor() so cached brokers follow the active
     * dispatcher and its later restoration.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function refreshEventDispatcher(Dispatcher $events): void
    {
        foreach ($this->brokers as $broker) {
            if ($broker instanceof PasswordBroker) {
                $broker->setDispatcher($events);
            }
        }
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        return $this->broker()->{$method}(...$parameters);
    }
}
