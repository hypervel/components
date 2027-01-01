<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Closure;
use Hypervel\Console\Events\AfterExecute as AfterExecuteCommand;
use Hypervel\Console\Events\BeforeExecute as BeforeExecuteCommand;
use Hypervel\Console\Events\ScheduledTaskStarting;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Telescope\Contracts\EntriesRepository;

use function is_null;

trait ListensForStorageOpportunities
{
    public const string COMMAND_DEPTH_CONTEXT_KEY = '__telescope.command_depth';

    /**
     * The callback that determines if Telescope should start recording.
     */
    protected static ?Closure $shouldListenCallback = null;

    /**
     * Register listeners that store the recorded Telescope entries.
     *
     * Registers worker-lifetime event listeners; runtime use would accumulate
     * duplicate listeners for every subsequent request/job.
     */
    #[BootOnly]
    public static function listenForStorageOpportunities(Container $app): void
    {
        static::recordEntriesForRequests($app);
        static::manageRecordingStateForCommands($app);
        static::storeEntriesAfterWorkerLoop($app);
    }

    /**
     * Set the callback that determines if Telescope should start recording.
     *
     * The callback persists in a static property for the worker lifetime
     * and is checked before every Telescope recording opportunity.
     */
    #[BootOnly]
    public static function shouldListenUsing(?Closure $callback): void
    {
        static::$shouldListenCallback = $callback;
    }

    /**
     * Determine if Telescope should start recording.
     */
    public static function shouldListen(): bool
    {
        if (is_null(static::$shouldListenCallback)) {
            return true;
        }

        return (bool) (static::$shouldListenCallback)();
    }

    /**
     * Record the entries in queue before the request termination.
     *
     * Registers a worker-lifetime request listener; runtime use would
     * accumulate duplicate listeners.
     */
    #[BootOnly]
    public static function recordEntriesForRequests(Container $app): void
    {
        $app->make(Dispatcher::class)
            ->listen(RequestReceived::class, function ($event) use ($app) {
                if (static::shouldListen()
                    && static::requestIsToApprovedUri($app->make(Request::class))
                ) {
                    static::startRecording($app->make(CacheFactory::class));
                }
            });
    }

    /**
     * Start recording for approved console commands and scheduled tasks.
     *
     * Registers worker-lifetime command and scheduled-task listeners; runtime
     * use would accumulate duplicate listeners.
     */
    #[BootOnly]
    public static function manageRecordingStateForCommands(Container $app): void
    {
        $events = $app->make(Dispatcher::class);

        $events->listen(BeforeExecuteCommand::class, function (BeforeExecuteCommand $event) use ($app): void {
            // The long-lived scheduler records only inside each finite task coroutine.
            if ($event->command->getName() === 'schedule:run') {
                return;
            }

            if (! static::commandIsApproved($event->command->getName())) {
                return;
            }

            $depth = (int) CoroutineContext::get(static::COMMAND_DEPTH_CONTEXT_KEY, 0);

            if ($depth === 0 && ! static::shouldListen()) {
                return;
            }

            CoroutineContext::set(static::COMMAND_DEPTH_CONTEXT_KEY, $depth + 1);

            if ($depth === 0) {
                static::startRecording($app->make(CacheFactory::class));
            }
        });

        // TelescopeServiceProvider::boot() registers watchers first, so the outer
        // AfterExecute entry reaches the queue before it is stored.
        $events->listen(AfterExecuteCommand::class, function (AfterExecuteCommand $event) use ($app): void {
            if ($event->command->getName() === 'schedule:run'
                || ! static::commandIsApproved($event->command->getName())
            ) {
                return;
            }

            $depth = (int) CoroutineContext::get(static::COMMAND_DEPTH_CONTEXT_KEY, 0);

            if ($depth === 0) {
                return;
            }

            CoroutineContext::set(static::COMMAND_DEPTH_CONTEXT_KEY, --$depth);

            if ($depth === 0) {
                static::store($app->make(EntriesRepository::class));
                static::stopRecording();
            }
        });

        $events->listen(ScheduledTaskStarting::class, function () use ($app): void {
            if (static::shouldListen() && static::commandIsApproved('schedule:run')) {
                static::startRecording($app->make(CacheFactory::class));
            }
        });
    }

    protected static function storeEntriesAfterWorkerLoop(Container $app): void
    {
        $events = $app->make(Dispatcher::class);
        $events->listen(JobProcessing::class, static function (JobProcessing $event) use ($app): void {
            if (($event->job instanceof SyncJob && $event->job->runsInline)
                || RecordingState::existing()?->job !== null
                || ! static::shouldListen()
            ) {
                return;
            }

            static::startRecording($app->make(CacheFactory::class));
            RecordingState::current()->job = $event->job;
        });

        $events->listen(JobAttempted::class, static function (JobAttempted $event) use ($app): void {
            $state = RecordingState::existing();
            if ($state?->job !== $event->job) {
                return;
            }

            try {
                // During cancellation leave pending entries to the coroutine's exit callback.
                if (! $event->canceled) {
                    static::store($app->make(EntriesRepository::class));
                }
            } finally {
                $state->job = null;
                static::stopRecording();
            }
        });
    }
}
