<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Closure;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\RedisConnection;
use RuntimeException;
use SessionHandlerInterface;
use UnexpectedValueException;

use function is_string;
use function session_create_id;

class RedisSessionHandler implements SessionHandlerInterface
{
    /**
     * Create a new Redis session handler instance.
     */
    public function __construct(
        protected RedisFactory $redis,
        protected string $connection,
        protected string $prefix,
        protected int $minutes,
    ) {
    }

    /**
     * Open the session.
     */
    public function open(string $savePath, string $sessionName): bool
    {
        return true;
    }

    /**
     * Close the session.
     */
    public function close(): bool
    {
        return true;
    }

    /**
     * Create a new session ID.
     */
    public function create_sid(): string
    {
        return session_create_id() ?: throw new RuntimeException('Unable to create a session ID.');
    }

    /**
     * Determine if the session ID exists.
     */
    public function validateId(string $id): bool
    {
        return $this->withConnection(
            fn (RedisConnection $connection): bool => $connection->exists($this->payloadKey($id)) > 0,
        );
    }

    /**
     * Read the session data.
     */
    public function read(string $sessionId): string
    {
        return $this->withConnection(function (RedisConnection $connection) use ($sessionId): string {
            $value = $connection->get($this->payloadKey($sessionId));

            if ($value !== false && ! is_string($value)) {
                throw new UnexpectedValueException('Redis returned an invalid session payload.');
            }

            return $value === false ? '' : $value;
        });
    }

    /**
     * Write the session data.
     */
    public function write(string $sessionId, string $data): bool
    {
        return $this->withConnection(
            fn (RedisConnection $connection): bool => $connection->setex(
                $this->payloadKey($sessionId),
                $this->lifetimeInSeconds(),
                $data,
            ) === true,
        );
    }

    /**
     * Destroy the given session.
     */
    public function destroy(string $sessionId): bool
    {
        return $this->withConnection(
            fn (RedisConnection $connection): bool => $connection->del($this->payloadKey($sessionId)) === 1,
        );
    }

    /**
     * Perform session garbage collection.
     */
    public function gc(int $lifetime): int
    {
        return 0;
    }

    /**
     * Get a payload key.
     */
    protected function payloadKey(string $sessionId): string
    {
        return $this->prefix . $sessionId;
    }

    /**
     * Get the configured session lifetime in seconds.
     */
    protected function lifetimeInSeconds(): int
    {
        return $this->minutes * 60;
    }

    /**
     * Execute an operation on a pinned raw Redis connection.
     *
     * @param Closure(RedisConnection): mixed $callback
     */
    protected function withConnection(Closure $callback): mixed
    {
        $redis = $this->redis->connection($this->connection)->ensureNotQueueing();

        return $redis->withConnection(
            static fn (RedisConnection $connection): mixed => $connection->withoutSerializationOrCompression(
                static fn (): mixed => $callback($connection),
            ),
            transform: false,
        );
    }
}
