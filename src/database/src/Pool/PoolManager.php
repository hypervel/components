<?php

declare(strict_types=1);

namespace Hypervel\Database\Pool;

use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;
use Throwable;

use function is_array;
use function str_starts_with;

class PoolManager
{
    /**
     * The cached pool instances.
     *
     * @var array<array-key, DatabasePool>
     */
    protected array $pools = [];

    /**
     * Create a pool manager.
     */
    public function __construct(
        protected Container $container
    ) {
    }

    /**
     * Get or create a pool for the given connection name.
     */
    public function pool(string $name): DatabasePool
    {
        while (true) {
            if (($pool = $this->pools[$name] ?? null) !== null) {
                if (! $pool->isClosed()) {
                    return $pool;
                }

                unset($this->pools[$name]);
            }

            $poolName = $this->getPoolName($name);

            if (($pool = $this->pools[$poolName] ?? null) !== null) {
                if (! $pool->isClosed()) {
                    return $pool;
                }

                unset($this->pools[$poolName]);
            }

            $pool = $this->container->make(DatabasePool::class, ['name' => $poolName]);

            try {
                $pool->start();
            } catch (Throwable $failure) {
                try {
                    $pool->close();
                } catch (Throwable $cleanupFailure) {
                    $failure = Coroutine::preferCancellation($failure, $cleanupFailure);
                }

                throw $failure;
            }

            $existing = $this->pools[$poolName] ?? null;

            if ($existing === null || $existing->isClosed()) {
                return $this->pools[$poolName] = $pool;
            }

            if ($existing === $pool) {
                return $pool;
            }

            // Cleanup can yield while the registered pool closes or is replaced.
            $pool->close();
        }
    }

    /**
     * Get the open pool for the given connection name, without creating one.
     */
    public function existing(string $name): ?DatabasePool
    {
        $pool = $this->pools[$name] ?? null;

        if ($pool === null || $pool->isClosed()) {
            $pool = $this->pools[$this->getPoolName($name)] ?? null;
        }

        return $pool === null || $pool->isClosed() ? null : $pool;
    }

    /**
     * Get the existing pools keyed by their physical connection names.
     *
     * @return array<array-key, DatabasePool>
     */
    public function getPools(): array
    {
        return $this->pools;
    }

    /**
     * Resolve the physical pool name for a requested connection name.
     */
    protected function getPoolName(string $name): string
    {
        $connectionName = ConnectionName::parse($name);

        if (! $connectionName->isRead()) {
            return $connectionName->base;
        }

        $config = $this->container->make('config')->array('database.connections', [])[$connectionName->base] ?? null;
        if ($config === null) {
            return $connectionName->base;
        }
        if (! is_array($config)) {
            throw new InvalidArgumentException("Database connection [{$connectionName->base}] must be an array.");
        }

        /** @var ConnectionFactory $factory */
        $factory = $this->container->make('db.factory');
        // Read records may be supplied entirely by the connection URL.
        $config = $factory->parseConfig($config, $connectionName->base);

        return $factory->hasReadConfig($config)
            ? $connectionName->requested
            : $connectionName->base;
    }

    /**
     * Check if a pool exists for the given connection name.
     */
    public function has(string $name): bool
    {
        return isset($this->pools[$this->getExistingPoolName($name)]);
    }

    /**
     * Remove a pool and close its connections.
     *
     * Closes a worker-shared pool; connections already checked out by
     * concurrent coroutines are destroyed on release.
     */
    #[BootOrTestsOnly]
    public function purge(string $name): void
    {
        $poolName = $this->getExistingPoolName($name);
        $pool = $this->pools[$poolName] ?? null;

        if ($pool !== null) {
            unset($this->pools[$poolName]);
            $pool->close();
        }
    }

    /**
     * Resolve an existing pool key for a requested connection name.
     */
    protected function getExistingPoolName(string $name): string
    {
        return isset($this->pools[$name])
            ? $name
            : $this->getPoolName($name);
    }

    /**
     * Remove every pool for a configured connection.
     *
     * This closes shared worker pools and affects every coroutine that
     * later resolves the same configured connection.
     */
    #[BootOrTestsOnly]
    public function purgeForConnection(string $name): void
    {
        $base = ConnectionName::parse($name)->base;
        $pools = [];

        foreach ($this->pools as $poolName => $pool) {
            $poolName = (string) $poolName;

            if ($poolName === $base || str_starts_with($poolName, $base . '::')) {
                $pools[$poolName] = $pool;
                unset($this->pools[$poolName]);
            }
        }

        $this->closePools($pools);
    }

    /**
     * Remove all pools and close their connections.
     *
     * Closes every worker-shared pool; connections already checked out by
     * concurrent coroutines are destroyed on release.
     */
    #[BootOrTestsOnly]
    public function purgeAll(): void
    {
        $pools = $this->pools;
        $this->pools = [];

        $this->closePools($pools);
    }

    /**
     * Close a finite set of detached pools.
     *
     * @param array<array-key, DatabasePool> $pools
     */
    private function closePools(array $pools): void
    {
        $exception = null;

        foreach ($pools as $pool) {
            try {
                $pool->close();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }
}
