<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue\Fixtures;

use Closure;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;

use function call_user_func;
use function func_get_args;
use function hash;
use function json_encode;

class FakeSqsJobWithDeduplication implements ShouldQueue
{
    use Queueable;

    protected static ?Closure $deduplicationIdFactory = null;

    public function handle(): void
    {
    }

    /**
     * Deduplication ID method called by SqsQueue.
     */
    public function deduplicationId(string $payload, string $queue): string
    {
        return static::$deduplicationIdFactory
            ? (string) call_user_func(static::$deduplicationIdFactory, $payload, $queue)
            : hash('sha256', json_encode(func_get_args()));
    }

    /**
     * Set the callable that will be used to generate deduplication IDs.
     */
    public static function createDeduplicationIdsUsing(?callable $factory = null): void
    {
        static::$deduplicationIdFactory = $factory;
    }

    /**
     * Indicate that deduplication IDs should be created normally and not using a custom factory.
     */
    public static function createDeduplicationIdsNormally(): void
    {
        static::$deduplicationIdFactory = null;
    }
}
