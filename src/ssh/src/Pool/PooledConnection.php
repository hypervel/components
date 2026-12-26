<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Pool;

use Hypervel\ConnectionPool\Connection as BaseConnection;
use Hypervel\Contracts\ConnectionPool\ConnectionPool;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Throwable;

use function hrtime;

class PooledConnection extends BaseConnection
{
    protected float $createdAt = 0.0;

    protected ?float $lifetimeDeadline = null;

    protected ?float $nextHeartbeatAt = null;

    protected ?Connection $connection = null;

    protected ?OperationContext $checkoutContext = null;

    protected bool $reused = false;

    /**
     * Create a pooled SSH connection.
     */
    public function __construct(
        Container $container,
        ConnectionPool $pool,
        protected PendingConnection $pendingConnection,
        protected Driver $driver,
        protected float $connectTimeout,
        protected float $authTimeout,
    ) {
        parent::__construct($container, $pool);
    }

    /**
     * Check out the physical connection for one logical operation.
     *
     * @return array{0: Connection, 1: bool}
     */
    public function checkout(OperationContext $context): array
    {
        if ($this->checkoutContext !== null) {
            throw new SshException('A pooled SSH connection cannot be checked out twice concurrently.');
        }

        $this->checkoutContext = $context;
        $this->reused = false;

        try {
            /** @var Connection $connection */
            $connection = $this->getConnection();

            return [$connection, $this->reused];
        } finally {
            $this->checkoutContext = null;
        }
    }

    /**
     * Reconnect the SSH connection.
     *
     * @phpstan-assert Connection $this->connection
     */
    public function reconnect(): bool
    {
        $context = $this->checkoutContext
            ?? throw new SshException('A pooled SSH connection can reconnect only during checkout.');

        $this->close();

        $this->connection = $this->driver->connect(
            $this->pendingConnection,
            $context,
            $this->connectTimeout,
            $this->authTimeout,
        );
        $this->createdAt = $this->monotonicSeconds();
        $this->lastUseTime = $this->createdAt;
        $this->lifetimeDeadline = $this->pool->getOptions()->jitteredLifetimeDeadline($this->createdAt);
        $this->nextHeartbeatAt = $this->nextHeartbeatDeadline($this->createdAt);
        $this->markValid();

        return true;
    }

    /**
     * Get the active SSH connection.
     */
    public function getActiveConnection(): Connection
    {
        if ($this->connection !== null && $this->check()) {
            $this->reused = true;
        } else {
            $this->reconnect();
        }

        $this->lastUseTime = $this->monotonicSeconds();

        return $this->connection;
    }

    /**
     * Check whether the pooled SSH connection is reusable.
     */
    public function check(): bool
    {
        if (! parent::check()) {
            return false;
        }

        $now = $this->monotonicSeconds();

        if ($this->lifetimeDeadline !== null && $now >= $this->lifetimeDeadline) {
            return false;
        }

        $context = $this->checkoutContext;

        if ($context === null) {
            return false;
        }

        if ($this->nextHeartbeatAt === null || $now < $this->nextHeartbeatAt) {
            return true;
        }

        try {
            if ($this->connection?->isAlive($context, $this->pool->getOptions()->heartbeatTimeout) !== true) {
                return false;
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return false;
        }

        $this->nextHeartbeatAt = $this->nextHeartbeatDeadline($this->monotonicSeconds());

        return true;
    }

    /**
     * Close the pooled SSH connection.
     */
    public function close(): bool
    {
        try {
            $this->connection?->disconnect();
        } finally {
            $this->connection = null;
            $this->markInvalid();
        }

        return true;
    }

    /**
     * Release the pooled SSH connection.
     */
    public function release(): void
    {
        if ($this->connection?->hasLiveChannels() === true) {
            $this->discard();

            return;
        }

        parent::release();
    }

    /**
     * Get a monotonic timestamp in seconds.
     */
    protected function monotonicSeconds(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Get the next heartbeat deadline from a monotonic timestamp.
     */
    protected function nextHeartbeatDeadline(float $now): ?float
    {
        $heartbeatInterval = $this->pool->getOptions()->heartbeatInterval;

        return $heartbeatInterval === null ? null : $now + $heartbeatInterval;
    }
}
