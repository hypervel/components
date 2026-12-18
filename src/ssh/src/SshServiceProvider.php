<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Ssh\Console\BenchmarkCommand;
use Hypervel\Ssh\Console\SoakCommand;
use Hypervel\Ssh\Contracts\Factory;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Support\ServiceProvider;

use function dirname;

class SshServiceProvider extends ServiceProvider
{
    /**
     * Register SSH services.
     */
    public function register(): void
    {
        $this->replaceConfigRecursivelyFrom(dirname(__DIR__) . '/config/ssh.php', 'ssh');

        $this->app->singleton('ssh', fn ($app) => new SshManager($app));
        $this->app->alias('ssh', Factory::class);
        $this->app->alias('ssh', SshManager::class);
    }

    /**
     * Bootstrap SSH services.
     */
    public function boot(): void
    {
        $this->app->make('events')->listen(BeforeServerFork::class, function (): void {
            if ($this->app->resolved(PoolManager::class)) {
                CoroutineCleanup::run($this->app->make(PoolManager::class)->purgeAll(...));
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                BenchmarkCommand::class,
                SoakCommand::class,
            ]);

            $this->publishes([
                dirname(__DIR__) . '/config/ssh.php' => config_path('ssh.php'),
            ], 'ssh-config');
        }
    }
}
