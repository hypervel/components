<?php

declare(strict_types=1);

namespace Hypervel\Queue\Capsule;

use DateInterval;
use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Queue\Concerns\RegistersQueueConnectors;
use Hypervel\Queue\QueueManager;
use Hypervel\Support\Traits\CapsuleManagerTrait;
use SensitiveParameter;
use UnitEnum;

/**
 * @mixin QueueManager
 * @mixin Queue
 */
class Manager
{
    use CapsuleManagerTrait;
    use RegistersQueueConnectors;

    /**
     * The queue manager instance.
     */
    protected QueueManager $manager;

    /**
     * Create a new queue capsule manager.
     */
    public function __construct(?Container $container = null)
    {
        $this->setupContainer($container ?: new Container);

        $this->setupDefaultConfiguration();

        $this->setupManager();

        $this->registerConnectors();
    }

    /**
     * Setup the default queue configuration options.
     */
    protected function setupDefaultConfiguration(): void
    {
        $this->container->make('config')->set('queue.default', 'default');
    }

    /**
     * Build the queue manager instance.
     */
    protected function setupManager(): void
    {
        $this->manager = new QueueManager($this->container);
    }

    /**
     * Register the default connectors that the component ships with.
     */
    protected function registerConnectors(): void
    {
        $this->registerDefaultConnectors($this->manager);
    }

    /**
     * Get the container used to resolve connector dependencies.
     */
    protected function connectorContainer(): ContainerContract
    {
        return $this->container;
    }

    /**
     * Get a connection instance from the global manager.
     */
    public static function connection(UnitEnum|string|null $connection = null): Queue
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->getConnection($connection);
    }

    /**
     * Push a new job onto the queue.
     */
    public static function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null, UnitEnum|string|null $connection = null): mixed
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->connection($connection)->push($job, $data, $queue);
    }

    /**
     * Push an array of jobs onto the queue.
     *
     * @param array<array-key, object|string> $jobs
     */
    public static function bulk(array $jobs, mixed $data = '', UnitEnum|string|null $queue = null, UnitEnum|string|null $connection = null): mixed
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->connection($connection)->bulk($jobs, $data, $queue);
    }

    /**
     * Push a new job onto the queue after (n) seconds.
     */
    public static function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null, UnitEnum|string|null $connection = null): mixed
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->connection($connection)->later($delay, $job, $data, $queue);
    }

    /**
     * Get a registered connection instance.
     */
    public function getConnection(UnitEnum|string|null $name = null): Queue
    {
        return $this->manager->connection($name);
    }

    /**
     * Register a connection with the manager.
     *
     * @param array<string, mixed> $config
     */
    public function addConnection(#[SensitiveParameter] array $config, string $name = 'default'): void
    {
        $this->container->make('config')->set("queue.connections.{$name}", $config);
    }

    /**
     * Get the queue manager instance.
     */
    public function getQueueManager(): QueueManager
    {
        return $this->manager;
    }

    /**
     * Pass dynamic instance methods to the manager.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->manager->{$method}(...$parameters);
    }

    /**
     * Dynamically pass methods to the default connection.
     *
     * @param array<array-key, mixed> $parameters
     */
    public static function __callStatic(string $method, array $parameters): mixed
    {
        return static::connection()->{$method}(...$parameters);
    }
}
