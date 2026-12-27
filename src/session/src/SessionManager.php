<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Manager;
use SessionHandlerInterface;
use UnitEnum;

use function Hypervel\Support\enum_value;
use function in_array;

/**
 * @mixin Store
 */
class SessionManager extends Manager
{
    public const string DEFAULT_REDIS_CONNECTION = 'session';

    /**
     * Call a custom driver creator.
     */
    protected function callCustomCreator(string $driver): Store
    {
        return $this->buildSession(parent::callCustomCreator($driver));
    }

    /**
     * Create an instance of the "null" session driver.
     */
    protected function createNullDriver(): Store
    {
        return $this->buildSession(new NullSessionHandler);
    }

    /**
     * Create an instance of the "array" session driver.
     */
    protected function createArrayDriver(): Store
    {
        return $this->buildSession(new ArraySessionHandler(
            $this->config->integer('session.lifetime')
        ));
    }

    /**
     * Create an instance of the "cookie" session driver.
     */
    protected function createCookieDriver(): Store
    {
        return $this->buildSession(new CookieSessionHandler(
            $this->container->make('cookie'),
            $this->config->integer('session.lifetime'),
            $this->config->boolean('session.expire_on_close'),
            $this->config,
        ));
    }

    /**
     * Create an instance of the file session driver.
     */
    protected function createFileDriver(): Store
    {
        return $this->createNativeDriver();
    }

    /**
     * Create an instance of the file session driver.
     */
    protected function createNativeDriver(): Store
    {
        $lifetime = $this->config->integer('session.lifetime');

        return $this->buildSession(new FileSessionHandler(
            $this->container->make('files'),
            $this->config->string('session.files'),
            $lifetime
        ));
    }

    /**
     * Create an instance of the database session driver.
     */
    protected function createDatabaseDriver(): Store
    {
        $table = $this->config->string('session.table');

        $lifetime = $this->config->integer('session.lifetime');

        return $this->buildSession(new DatabaseSessionHandler(
            $this->container->make('db'),
            $this->config->nullableString('session.connection'),
            $table,
            $lifetime,
            $this->container
        ));
    }

    // REMOVED: getDatabaseConnection(); handlers resolve named connections in the current coroutine.

    // REMOVED: createApcDriver() and createMemcachedDriver(); unsupported cache-backed session drivers.

    /**
     * Create an instance of the Redis session driver.
     */
    protected function createRedisDriver(): Store
    {
        $connection = $this->config->nullableString('session.connection');

        if ($connection === null || $connection === '') {
            $connection = self::DEFAULT_REDIS_CONNECTION;
        }

        return $this->buildSession(new RedisSessionHandler(
            $this->container->make(RedisFactory::class),
            $connection,
            $this->config->string('session.prefix'),
            $this->config->integer('session.lifetime'),
        ));
    }

    // REMOVED: createDynamodbDriver(), createCacheBased() and createCacheHandler();
    // unsupported cache-backed session drivers.

    /**
     * Build the session instance.
     */
    protected function buildSession(SessionHandlerInterface $handler): Store
    {
        return $this->config->boolean('session.encrypt')
            ? $this->buildEncryptedSession($handler)
            : new Store(
                $this->config->string('session.cookie'),
                $handler,
                null,
                $this->config->string('session.serialization')
            );
    }

    /**
     * Build the encrypted session instance.
     */
    protected function buildEncryptedSession(SessionHandlerInterface $handler): EncryptedStore
    {
        return new EncryptedStore(
            $this->config->string('session.cookie'),
            $handler,
            $this->container->make(Encrypter::class),
            null,
            $this->config->string('session.serialization'),
        );
    }

    /**
     * Determine if requests for the same session should wait for each to finish before executing.
     */
    public function shouldBlock(): bool
    {
        return $this->config->boolean('session.block');
    }

    /**
     * Get the name of the cache store / driver that should be used to acquire session locks.
     */
    public function blockDriver(): ?string
    {
        return $this->config->nullableString('session.block_store');
    }

    /**
     * Get the maximum number of seconds the session lock should be held for.
     */
    public function defaultRouteBlockLockSeconds(): int
    {
        return $this->config->integer('session.block_lock_seconds');
    }

    /**
     * Get the maximum number of seconds to wait while attempting to acquire a route block session lock.
     */
    public function defaultRouteBlockWaitSeconds(): int
    {
        return $this->config->integer('session.block_wait_seconds');
    }

    /**
     * Get the session configuration.
     *
     * @return array<string, mixed>
     */
    public function getSessionConfig(): array
    {
        return $this->config->array('session');
    }

    /**
     * Determine whether the scheduler collects expired sessions for the configured driver.
     *
     * @internal
     * @param array<string, mixed> $config
     */
    public static function usesScheduledGarbageCollection(array $config): bool
    {
        return in_array($config['driver'] ?? null, ['database', 'file', 'native'], true)
            && $config['garbage_collection']['enabled'];
    }

    /**
     * Get the default session driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->string('session.driver');
    }

    /**
     * Set the default session driver name.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $this->config->set('session.driver', $name);
    }
}
