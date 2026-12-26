<?php

declare(strict_types=1);

namespace Hypervel\Database\Capsule;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Connection;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Database\SimpleConnectionResolver;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Traits\CapsuleManagerTrait;
use SensitiveParameter;
use UnitEnum;

/**
 * Standalone database manager for non-production use outside full application bootstrap.
 *
 * Uses SimpleConnectionResolver to retain non-pooled connections, including
 * in-memory SQLite databases, without requiring full application bootstrap.
 *
 * For production Swoole applications with connection pooling, use the full
 * Hypervel application with ConnectionResolver instead.
 */
class Manager
{
    use CapsuleManagerTrait;

    /**
     * The database manager instance.
     */
    protected DatabaseManager $manager;

    /**
     * Create a new database capsule manager.
     */
    public function __construct(?ContainerContract $container = null)
    {
        $this->setupContainer($container ?: new Container);

        // Once we have the container setup, we will setup the default configuration
        // options in the container "config" binding. This will make the database
        // manager work correctly out of the box without extreme configuration.
        $this->setupDefaultConfiguration();

        $this->setupManager();
    }

    /**
     * Setup the default database configuration options.
     */
    protected function setupDefaultConfiguration(): void
    {
        $this->container->make('config')->set('database.default', 'default');
    }

    /**
     * Build the database manager instance.
     */
    protected function setupManager(): void
    {
        $factory = new ConnectionFactory($this->container);

        $this->manager = new DatabaseManager($this->container, $factory);

        // Bind a simple non-pooled resolver for Capsule use.
        // This is required because DatabaseManager delegates connection
        // resolution to the internal 'db.resolver' binding.
        $this->container->instance(
            'db.resolver',
            new SimpleConnectionResolver($this->manager)
        );
    }

    /**
     * Get a connection instance from the global manager.
     */
    public static function connection(?string $connection = null): Connection
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->getConnection($connection);
    }

    /**
     * Get a fluent query builder instance.
     *
     * @param Builder|Closure|EloquentBuilder<*>|Expression|Relation<*, *, *>|string|UnitEnum $table
     */
    public static function table(Closure|Builder|EloquentBuilder|Relation|Expression|UnitEnum|string $table, ?string $as = null, ?string $connection = null): Builder
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->connection($connection)->table($table, $as);
    }

    /**
     * Get a schema builder instance.
     */
    public static function schema(?string $connection = null): SchemaBuilder
    {
        // @phpstan-ignore method.nonObject (`setAsGlobal()` sets the instance)
        return static::$instance->connection($connection)->getSchemaBuilder();
    }

    /**
     * Get a registered connection instance.
     */
    public function getConnection(?string $name = null): Connection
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
        $configuration = $this->container->make('config');
        $connections = $configuration->array('database.connections', []);

        $connections[$name] = $config;

        $configuration->set('database.connections', $connections);
    }

    /**
     * Bootstrap Eloquent so it is ready for usage.
     *
     * The resolver and dispatcher persist in Eloquent's static properties for
     * the worker lifetime and are used by every model across all coroutines.
     */
    #[BootOnly]
    public function bootEloquent(): void
    {
        Eloquent::setConnectionResolver($this->manager);

        // If we have an event dispatcher instance, we will go ahead and register it
        // with the Eloquent ORM, allowing for model callbacks while creating and
        // updating "model" instances; however, it is not necessary to operate.
        if ($dispatcher = $this->getEventDispatcher()) {
            Eloquent::setEventDispatcher($dispatcher);
        }
    }

    // REMOVED: Capsule's setter writes unused configuration and cannot safely
    // define a connection-wide row shape. Use Query\Builder::fetchUsing() per query.

    /**
     * Get the database manager instance.
     */
    public function getDatabaseManager(): DatabaseManager
    {
        return $this->manager;
    }

    /**
     * Get the current event dispatcher instance.
     */
    public function getEventDispatcher(): ?Dispatcher
    {
        if ($this->container->bound('events')) {
            return $this->container->make('events');
        }

        return null;
    }

    /**
     * Set the event dispatcher instance to be used by connections.
     */
    public function setEventDispatcher(Dispatcher $dispatcher): void
    {
        $this->container->instance('events', $dispatcher);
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
