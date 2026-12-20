<?php

declare(strict_types=1);

namespace Hypervel\LaravelBridge\Queue;

use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\Queue;
use Hypervel\Queue\QueueProtocol;
use Hypervel\Support\Attributes\BootOnly;

use function class_alias;
use function class_exists;

class QueueBridge
{
    private const string LARAVEL_HANDLER_CLASS = 'Illuminate\Queue\CallQueuedHandler';

    /**
     * Use Laravel's queue payloads, signals and locks throughout the worker.
     *
     * Switching while jobs run changes lock ownership lookups and the model
     * alias persists for the lifetime of the process.
     *
     * @internal
     */
    #[BootOnly]
    public static function boot(Application $app): void
    {
        Queue::useProtocol(new QueueProtocol(
            objectJobHandler: self::LARAVEL_HANDLER_CLASS . '@call',
            logContextKey: 'illuminate:log:context',
            restartSignalKey: 'illuminate:queue:restart',
            queuePausedKeyPrefix: 'illuminate:queue:paused:',
            allQueuesPausedKey: 'illuminate:queues:paused',
            uniqueLockPrefix: 'laravel_unique_job:',
            debounceLockPrefix: 'laravel_debounced_job:',
            overlapLockPrefix: 'laravel-queue-overlap:',
            fileFailedJobsLockKey: 'laravel-failed-jobs',
            uniqueJobCacheStoreContextKey: 'laravel_unique_job_cache_store',
            uniqueJobKeyContextKey: 'laravel_unique_job_key',
            uniqueJobLockOwnerContextKey: 'laravel_unique_job_lock_owner',
        ));

        // The container resolves the handler, while PHP restores model identifiers directly.
        $app->alias(CallQueuedHandler::class, self::LARAVEL_HANDLER_CLASS);

        if (! class_exists('Illuminate\Contracts\Database\ModelIdentifier', autoload: false)) {
            class_alias(ModelIdentifier::class, 'Illuminate\Contracts\Database\ModelIdentifier');
        }
    }
}
