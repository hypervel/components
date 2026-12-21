<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog;

use Hypervel\ActivityLog\Commands\CleanActivityLogCommand;
use Hypervel\ActivityLog\Integrations\Tenancy\TenancyIntegration;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\ActivityLog\Support\ActivityLogStatus;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\TenancyManager;

use function dirname;

class ActivityLogServiceProvider extends ServiceProvider
{
    /**
     * Register activity log services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__) . '/config/activity-log.php',
            'activity-log',
        );

        $this->app->bind(ActivityLogger::class);
        $this->app->scoped(CauserResolver::class);
        $this->app->scoped(ActivityLogStatus::class);
        $this->app->scoped(ActivityBuffer::class);
    }

    /**
     * Bootstrap activity log services.
     */
    public function boot(Dispatcher $events, Repository $config): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($config): void {
            if ($config->boolean('activity-log.cleanup.enabled')) {
                $schedule->command(CleanActivityLogCommand::class, ['--force'])->cron($config->string('activity-log.cleanup.schedule'))
                    ->onOneServer()->withoutOverlapping()->runInBackground();
            }
        });

        $this->registerActivityBufferFlushing($events);

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->booted(function (): void {
                $this->app->make(TenancyIntegration::class)->initialize(
                    $this->app->make(ActivityLogConfiguration::class),
                );
            });
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                CleanActivityLogCommand::class,
            ]);

            $this->publishes([
                dirname(__DIR__) . '/config/activity-log.php' => config_path(
                    'activity-log.php',
                ),
            ], 'activity-log-config');

            $this->publishesMigrations([
                dirname(__DIR__)
                . '/database/publish/2026_08_04_000000_create_activity_log_table.php' => database_path(
                    'migrations/2026_08_04_000000_create_activity_log_table.php',
                ),
            ], 'activity-log-migrations');
        }
    }

    /**
     * Register activity buffer lifecycle boundaries.
     */
    protected function registerActivityBufferFlushing(Dispatcher $events): void
    {
        $this->app->terminating(static function (): void {
            ActivityBuffer::finalizeCurrent();
        });

        $events->observe(
            JobAttempted::class,
            static function (string $_event, array $payload): void {
                /** @var JobAttempted $attempt */
                $attempt = $payload[0];

                // Sync jobs share their caller's coroutine and buffer, so the
                // enclosing HTTP or console boundary owns the flush.
                if ($attempt->job instanceof SyncJob) {
                    return;
                }

                ActivityBuffer::finalizeCurrent();
            },
        );

        // ActivityBuffer registers its coroutine-exit fallback lazily after it
        // first owns work; process shutdown is not a valid scoped boundary.
    }
}
