<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\ServiceProvider;

class SessionServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->registerSessionManager();
        $this->registerSessionDriver();

        $this->commands([
            Console\SessionGarbageCollectCommand::class,
            Console\SessionTableCommand::class,
        ]);
    }

    /**
     * Schedule garbage collection for database and file sessions.
     */
    public function boot(Repository $config): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($config): void {
            if (SessionManager::usesScheduledGarbageCollection($config->array('session'))) {
                $event = $schedule->command('session:garbage-collect')
                    ->cron($config->string('session.garbage_collection.schedule'))->runInBackground();

                // Local session files must be collected on every node that stores them.
                if ($config->string('session.driver') === 'database') {
                    $event->onOneServer()->withoutOverlapping();
                }
            }
        });
    }

    /**
     * Register the session manager instance.
     */
    protected function registerSessionManager(): void
    {
        $this->app->singleton('session', fn ($app) => new SessionManager($app));
    }

    /**
     * Register the session driver instance.
     */
    protected function registerSessionDriver(): void
    {
        $this->app->singleton('session.store', fn ($app) => $app->make('session')->driver());
    }
}
