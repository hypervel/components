<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function swoole_last_error;

/**
 * Classify Redis cancellation and preserve failure precedence during cleanup.
 *
 * @internal
 */
class RedisCancellation
{
    /**
     * Resolve an exact or native phpredis cancellation.
     *
     * Call swoole_clear_error() immediately before the native operation, so an earlier
     * cancellation the coroutine already handled cannot be mistaken for this one.
     */
    public static function cancellationFrom(Throwable $exception, string $message): ?CanceledException
    {
        // @phpstan-ignore hypervel.cancellation.exactType (the classification primitive for phpredis failures)
        if ($exception instanceof CanceledException) {
            return $exception;
        }

        // A handled cancellation can leave the coroutine marked canceled. Require
        // evidence from the current operation before replacing a Redis exception.
        if (($exception instanceof RedisException || $exception instanceof RedisClusterException)
            && (Coroutine::causedByCancellation($exception) || self::socketWasCanceled())
        ) {
            return new CanceledException($message, previous: $exception);
        }

        return null;
    }

    /**
     * Determine if the most recent socket operation was canceled.
     */
    public static function socketWasCanceled(): bool
    {
        return swoole_last_error() === SOCKET_ECANCELED && EngineCoroutine::isCanceled();
    }

    /**
     * Preserve cancellation before closing a socket with unread replies.
     */
    public static function closeAfterFailedExec(Redis|RedisCluster $client, ?Throwable $failure = null): false
    {
        // A failed close can replace the socket error. Preserve any cancellation
        // already carried by the failure so callers can identify the interrupted operation.
        if (self::socketWasCanceled() && ($failure === null || ! Coroutine::causedByCancellation($failure))) {
            $failure = new CanceledException('Executing the Redis transaction was canceled.', previous: $failure);
        }

        if ($client instanceof RedisCluster || $client->isConnected()) {
            $client->close();
        }

        if ($failure !== null) {
            throw $failure;
        }

        return false;
    }

    /**
     * Throw an operation or cleanup failure using cancellation precedence.
     */
    public static function throwOperationOrCleanupFailure(
        ?Throwable $operationFailure,
        ?Throwable $cleanupFailure,
    ): void {
        if ($operationFailure !== null && Coroutine::causedByCancellation($operationFailure)) {
            throw $operationFailure;
        }

        if ($cleanupFailure !== null && Coroutine::causedByCancellation($cleanupFailure)) {
            throw $cleanupFailure;
        }

        if ($cleanupFailure !== null) {
            throw $cleanupFailure;
        }

        if ($operationFailure !== null) {
            throw $operationFailure;
        }
    }
}
