<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;
use ReflectionException;
use RuntimeException;
use SensitiveParameter;

use function array_key_exists;
use function method_exists;
use function ucfirst;

abstract class MultipleInstanceManager
{
    use RebindsCallbacksToSelf;

    /**
     * The configuration repository instance.
     */
    protected Repository $config;

    /**
     * The array of resolved instances.
     *
     * @var array<string, mixed>
     */
    protected array $instances = [];

    /**
     * The registered custom instance creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The key name of the "driver" equivalent configuration option.
     */
    protected string $driverKey = 'driver';

    /**
     * Create a new manager instance.
     */
    public function __construct(
        protected Application $app
    ) {
        $this->config = $app->make('config');
    }

    /**
     * Get the default instance name.
     */
    abstract public function getDefaultInstance(): string;

    /**
     * Set the default instance name.
     *
     * Implementations typically mutate process-global config; per-request use races
     * across coroutines. Use coroutine Context for request-scoped overrides.
     */
    #[BootOnly]
    abstract public function setDefaultInstance(string $name): void;

    /**
     * Get the instance specific configuration.
     *
     * @return array<string, mixed>
     */
    abstract public function getInstanceConfig(string $name): array;

    /**
     * Get an instance by name.
     */
    public function instance(?string $name = null): mixed
    {
        $name = $name === null || $name === ''
            ? $this->getDefaultInstance()
            : $name;

        return $this->instances[$name] = $this->get($name);
    }

    /**
     * Attempt to get an instance from the local cache.
     */
    protected function get(string $name): mixed
    {
        return $this->instances[$name] ?? $this->resolve($name);
    }

    /**
     * Resolve the given instance.
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    protected function resolve(string $name): mixed
    {
        $config = $this->getInstanceConfig($name);

        if (! array_key_exists($this->driverKey, $config)) {
            throw new RuntimeException("Instance [{$name}] does not specify a {$this->driverKey}.");
        }

        $driverName = $config[$this->driverKey];

        if (isset($this->customCreators[$driverName])) {
            return $this->callCustomCreator($config);
        }

        $createMethod = 'create' . ucfirst($driverName) . ucfirst($this->driverKey);

        if (method_exists($this, $createMethod)) {
            return $this->{$createMethod}($config);
        }

        $createMethod = 'create' . Str::studly($driverName) . ucfirst($this->driverKey);

        if (method_exists($this, $createMethod)) {
            return $this->{$createMethod}($config);
        }

        throw new InvalidArgumentException("Instance {$this->driverKey} [{$config[$this->driverKey]}] is not supported.");
    }

    /**
     * Call a custom instance creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(#[SensitiveParameter] array $config): mixed
    {
        return $this->customCreators[$config[$this->driverKey]]($this->app, $config);
    }

    /**
     * Unset the given instances.
     *
     * Mutates the singleton's instance cache; concurrent coroutines may
     * already hold a reference to the forgotten instance and next resolution
     * will rebuild.
     *
     * @param null|array<array-key, string>|string $name
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetInstance(array|string|null $name = null): static
    {
        $name ??= $this->getDefaultInstance();

        foreach ((array) $name as $instanceName) {
            if (isset($this->instances[$instanceName])) {
                unset($this->instances[$instanceName]);
            }
        }

        return $this;
    }

    /**
     * Disconnect the given instance and remove from local cache.
     *
     * Mutates the singleton's instance cache; concurrent coroutines may
     * already hold a reference to the instance and next resolution will
     * rebuild.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function purge(?string $name = null): void
    {
        $name ??= $this->getDefaultInstance();

        unset($this->instances[$name]);
    }

    /**
     * Register a custom instance creator Closure.
     *
     * Anonymous closures run in this manager's class scope; non-static closures
     * also receive the manager as $this.
     *
     * The callback persists in the singleton's customCreators array for the
     * worker lifetime and applies to every subsequent instance resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $name, Closure $callback): static
    {
        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $e) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $e);
        }

        $this->customCreators[$name] = $callback;

        return $this;
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's application and configuration references without
     * rebuilding resolved instances; per-request use races across coroutines and
     * breaks every concurrent resolution through this manager.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Application $app): static
    {
        $this->app = $app;
        $this->config = $app->make('config');

        return $this;
    }

    /**
     * Dynamically call the default instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        return $this->instance()->{$method}(...$parameters);
    }
}
