<?php

declare(strict_types=1);

namespace Hypervel\RateLimiter;

use Closure;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\RateLimiter\Contracts\Store;
use Hypervel\RateLimiter\Swoole\TableManager;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\MultipleInstanceManager;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use UnitEnum;

use function get_debug_type;
use function Hypervel\Support\enum_value;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;
use function trim;

/**
 * @mixin Limiter
 */
class RateLimiter extends MultipleInstanceManager
{
    use Macroable {
        __call as macroCall;
    }

    /**
     * The configured named limiter callbacks.
     *
     * @var array<string, Closure>
     */
    protected array $limiters = [];

    /**
     * The optional store selected for each named limiter.
     *
     * @var array<string, string>
     */
    protected array $limiterStores = [];

    /**
     * The callbacks used to resolve scopes for named limiter keys.
     *
     * @var list<Closure(string): ?string>
     */
    protected array $keyScopeResolvers = [];

    /**
     * Get a limiter store by name.
     */
    public function store(UnitEnum|string|null $name = null): Limiter
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        /** @var Limiter */
        return $this->instance($name);
    }

    /**
     * Register a named rate limiter configuration.
     *
     * On the shared manager, the callback and store selection persist for
     * the worker lifetime and affect every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function for(
        UnitEnum|string $name,
        Closure $callback,
        UnitEnum|string|null $store = null,
    ): static {
        $name = $this->normalizeName($name);

        $this->limiters[$name] = $callback;

        if ($store === null) {
            unset($this->limiterStores[$name]);
        } else {
            $this->limiterStores[$name] = $this->normalizeName($store);
        }

        return $this;
    }

    /**
     * Get the given named rate limiter.
     */
    public function limiter(UnitEnum|string $name): ?Closure
    {
        return $this->limiters[$this->normalizeName($name)] ?? null;
    }

    /**
     * Get the store registered for a named rate limiter.
     */
    public function limiterStore(UnitEnum|string $name): ?string
    {
        return $this->limiterStores[$this->normalizeName($name)] ?? null;
    }

    /**
     * Register a named limiter key scope resolver.
     *
     * Each non-null callback is appended in registration order, while
     * passing null clears every registered callback. On the shared manager,
     * the callbacks persist for the worker lifetime and affect every
     * subsequent named limiter operation.
     *
     * @param null|(Closure(string): ?string) $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveKeyScopeUsing(?Closure $resolver): void
    {
        if ($resolver === null) {
            $this->keyScopeResolvers = [];

            return;
        }

        $this->keyScopeResolvers[] = $resolver;
    }

    /**
     * Get the default rate limiter store name.
     */
    public function getDefaultInstance(): string
    {
        return $this->config->string('rate-limiter.default');
    }

    /**
     * Set the default rate limiter store name.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultInstance(string $name): void
    {
        $this->config->set('rate-limiter.default', $name);
    }

    /**
     * Get the store-specific configuration.
     */
    public function getInstanceConfig(string $name): array
    {
        $config = $this->config->nullableArray('rate-limiter.stores.' . $name, null);

        if ($config === null) {
            throw new InvalidArgumentException("Rate limiter store [{$name}] is not defined.");
        }

        return [...$config, 'name' => $name];
    }

    /**
     * Resolve a store and wrap it in the public limiter API.
     */
    protected function resolve(string $name): Limiter
    {
        $store = parent::resolve($name);

        if (! $store instanceof Store) {
            throw new InvalidArgumentException(sprintf(
                'Rate limiter driver [%s] must return an instance of [%s].',
                get_debug_type($store),
                Store::class,
            ));
        }

        return new Limiter(
            $store,
            new KeyResolver(
                $this->config->string('rate-limiter.prefix'),
                fn (string $limiterName): array => $this->resolveKeyScopes($limiterName),
            ),
        );
    }

    /**
     * Resolve the contributed scopes for a named limiter.
     *
     * @return list<string>
     */
    protected function resolveKeyScopes(string $limiterName): array
    {
        $scopes = [];

        foreach ($this->keyScopeResolvers as $resolver) {
            $scope = $resolver($limiterName);

            if ($scope !== null) {
                $scopes[] = $scope;
            }
        }

        return $scopes;
    }

    protected function createDriver(string $driver, #[SensitiveParameter] array $config): Store
    {
        return match ($driver) {
            'worker-array' => $this->createWorkerArrayDriver(),
            'database' => $this->createDatabaseDriver($config),
            'redis' => $this->createRedisDriver($config),
            'swoole' => $this->createSwooleDriver($config),
            default => throw new InvalidArgumentException("Rate limiter driver [{$driver}] is not supported. Use worker-array, database, redis or swoole, or register a custom driver."),
        };
    }

    /**
     * Create a worker-lifetime array store.
     */
    protected function createWorkerArrayDriver(): Store
    {
        return new WorkerArrayStore;
    }

    /**
     * Create a database store.
     *
     * @param array<string, mixed> $config
     */
    protected function createDatabaseDriver(array $config): Store
    {
        $connection = $config['connection'] ?? $this->config->string('database.default');
        $table = $config['table'];

        if (! is_string($connection) || trim($connection) === '') {
            throw new InvalidArgumentException(isset($config['connection'])
                ? 'The rate limiter database connection must be null or a non-empty string.'
                : 'Set database.default or specify a connection for the rate limiter database store.');
        }

        if (! is_string($table) || $table === '') {
            throw new InvalidArgumentException('The rate limiter database table must be a non-empty string.');
        }

        return new DatabaseStore(
            $this->app->make(ConnectionResolverInterface::class),
            $connection,
            $table,
        );
    }

    /**
     * Create a Redis store.
     *
     * @param array<string, mixed> $config
     */
    protected function createRedisDriver(array $config): Store
    {
        $connection = $config['connection'];

        if (! is_string($connection) || $connection === '') {
            throw new InvalidArgumentException('The rate limiter Redis connection must be a non-empty string.');
        }

        return new RedisStore(
            $this->app->make(RedisFactory::class),
            $connection,
        );
    }

    /**
     * Create a Swoole store.
     *
     * @param array<string, mixed> $config
     */
    protected function createSwooleDriver(array $config): Store
    {
        $name = $config['name'] ?? null;
        $memoryLimitBuffer = $config['memory_limit_buffer'] ?? 0.05;

        if (! is_string($name) || $name === '') {
            throw new InvalidArgumentException(
                'The resolved Swoole rate limiter store configuration is missing its manager-supplied name.'
            );
        }

        if (! is_float($memoryLimitBuffer) && ! is_int($memoryLimitBuffer)) {
            throw new InvalidArgumentException('The Swoole rate limiter memory limit buffer must be numeric.');
        }

        return new SwooleStore(
            $this->app->make(TableManager::class)->get($name),
            (float) $memoryLimitBuffer,
            $this->app->make(LoggerInterface::class),
        );
    }

    /**
     * Normalize an enum or string manager name.
     */
    protected function normalizeName(UnitEnum|string $name): string
    {
        return $name instanceof UnitEnum
            ? (string) enum_value($name)
            : $name;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Dynamically call a macro or the default limiter.
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return parent::__call($method, $parameters);
    }
}
