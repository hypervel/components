<?php

declare(strict_types=1);

namespace Hypervel\Server;

use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Core\Events\OnManagerStart;
use Hypervel\Core\Events\OnStart;
use Hypervel\Core\Events\OnWorkerExit;
use Hypervel\Server\Commands\ServerRecycleWorkersCommand;
use Hypervel\Server\Commands\ServerStartCommand;
use Hypervel\Server\Listeners\AfterWorkerStartListener;
use Hypervel\Server\Listeners\InitProcessTitleListener;
use Hypervel\Server\Listeners\ShutdownOnInterruptListener;
use Hypervel\ServerProcess\Events\BeforeProcessHandle;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Support\ServiceProvider;
use Swoole\Server as SwooleServer;

class ServerServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton(SwooleServer::class, fn ($app) => $app->make(SwooleServerFactory::class)($app));

        $this->commands([
            ServerRecycleWorkersCommand::class,
            ServerStartCommand::class,
        ]);
    }

    /**
     * Bootstrap the service provider.
     */
    public function boot(): void
    {
        $events = $this->app->make('events');

        $events->listen(BeforeServerFork::class, static function (): void {
            CoroutineCleanup::closeAll();
        });

        $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event) {
            $this->app->make(AfterWorkerStartListener::class)->handle($event);
        });

        $events->listen(OnStart::class, function (OnStart $event) {
            $this->app->make(InitProcessTitleListener::class)->handle($event);
        });

        $events->listen(OnManagerStart::class, function (OnManagerStart $event) {
            $this->app->make(InitProcessTitleListener::class)->handle($event);
        });

        $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event) {
            $this->app->make(InitProcessTitleListener::class)->handle($event);
        });

        $events->listen(BeforeProcessHandle::class, function (BeforeProcessHandle $event) {
            $this->app->make(InitProcessTitleListener::class)->handle($event);
        });

        $events->listen(OnStart::class, function (OnStart $event): void {
            $this->app->make(ShutdownOnInterruptListener::class)->handle($event);
        });

        $events->listen(OnManagerStart::class, function (OnManagerStart $event): void {
            $this->app->make(ShutdownOnInterruptListener::class)->handle($event);
        });

        $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event): void {
            $this->app->make(ShutdownOnInterruptListener::class)->handle($event);
        });

        $events->listen(OnWorkerExit::class, function (OnWorkerExit $event): void {
            $this->app->make(ShutdownOnInterruptListener::class)->handle($event);
        });
    }
}
