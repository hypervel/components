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

        // phpredis may close the failed stream before throwing, clearing the socket error.
        // Without a cancellation cause or that error, preserve the original Redis exception.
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
        // Closing clears the socket error. Leave failures that already carry cancellation
        // intact so the caller can still identify the operation that was interrupted.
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
