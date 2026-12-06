<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Pool;

use Hypervel\ConnectionPool\ConnectionPool;
use Hypervel\Contracts\ConnectionPool\Connection;
use Hypervel\Contracts\Container\Container;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Ssh\PendingConnection;
use InvalidArgumentException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function hrtime;
use function is_finite;
use function is_float;
use function is_int;

class SshPool extends ConnectionPool
{
    protected float $lastReleaseAt = 0.0;

    protected float $authTimeout;

    protected int $activeBorrowAttempts = 0;

    /**
     * Create an SSH connection pool.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        Container $container,
        string $name,
        protected PoolManager $poolManager,
        protected PendingConnection $pendingConnection,
        protected Driver $driver,
        array $config = [],
    ) {
        $authTimeout = $config['auth_timeout'] ?? null;

        if ((! is_int($authTimeout) && ! is_float($authTimeout))
            || ! is_finite((float) $authTimeout)
            || $authTimeout <= 0
        ) {
            throw new InvalidArgumentException(
                'SSH pool option [auth_timeout] must be a finite number greater than 0.',
            );
        }

        $this->authTimeout = (float) $authTimeout;
        unset($config['auth_timeout']);

        if (($config['idle_check_interval'] ?? null) !== null) {
            throw new InvalidArgumentException(
                'SSH pool option [idle_check_interval] is unsupported because health checks require an active checkout.',
            );
        }

        parent::__construct($container, $name, $config);
    }

    /**
     * Borrow a connection from the pool.
     */
    public function borrow(): Connection
    {
        ++$this->activeBorrowAttempts;

        try {
            return parent::borrow();
        } finally {
            --$this->activeBorrowAttempts;
            $this->forgetIfUnused();
        }
    }

    /**
     * Release a connection back to the pool.
     */
    public function release(Connection $connection): void
    {
        $this->lastReleaseAt = hrtime(true) / 1e9;

        parent::release($connection);
    }

    /**
     * Get the last time a connection was released to this pool.
     */
    public function lastReleaseAt(): float
    {
        return $this->lastReleaseAt;
    }

    /**
     * Close this pool and detach it from the manager.
     */
    public function close(): void
    {
        // Detach before physical teardown can yield so lookups never receive a closed pool.
        $this->poolManager->forget($this->name, $this);
        parent::close();
    }

    /**
     * Evict one idle connection regardless of the configured minimum.
     */
    public function evictOneIdleConnection(): bool
    {
        $connection = $this->popIdleConnection();

        if ($connection === false) {
            return false;
        }

        $this->destroyConnection($connection);

        return true;
    }

    /**
     * Create a new pooled SSH connection.
     */
    protected function createConnection(): Connection
    {
        while (! $this->poolManager->tryReserveSession()) {
            if (! $this->poolManager->evictOneIdleSession()) {
                throw new ConcurrencyLimitException(
                    "The SSH pooled session budget is exhausted at [{$this->poolManager->getSessionReservationCount()}] reservations."
                );
            }
        }

        try {
            return new PooledConnection(
                container: $this->container,
                pool: $this,
                pendingConnection: $this->pendingConnection,
                driver: $this->driver,
                connectTimeout: $this->options->connectTimeout,
                authTimeout: $this->authTimeout,
            );
        } catch (Throwable $exception) {
            $this->poolManager->releaseSessionReservation();

            throw $exception;
        }
    }

    /**
     * Destroy a managed connection and release its worker reservation.
     */
    protected function destroyConnection(Connection $connection): void
    {
        $this->ensureManaged($connection);

        $cancellation = null;

        try {
            parent::destroyConnection($connection);
        } catch (CanceledException $exception) {
            $cancellation = $exception;

            throw $exception;
        } finally {
            try {
                try {
                    $this->poolManager->releaseSessionReservation();
                } finally {
                    $this->forgetIfUnused();
                }
            } catch (Throwable $exception) {
                if ($cancellation === null) {
                    throw $exception;
                }

                $this->report($exception);
            }
        }
    }

    /**
     * Remove this pool after its final connection and active checkout attempt end.
     */
    protected function forgetIfUnused(): void
    {
        if ($this->activeBorrowAttempts === 0 && $this->getManagedCount() === 0) {
            $this->poolManager->forget($this->name, $this);
        }
    }
}
