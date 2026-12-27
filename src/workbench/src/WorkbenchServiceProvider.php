<?php

declare(strict_types=1);

namespace Hypervel\Workbench;

use Composer\InstalledVersions;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Foundation\Console\AboutCommand;
use Hypervel\Support\ServiceProvider;
use Hypervel\Workbench\Http\Middleware\CatchDefaultRoute;

use function array_filter;
use function Hypervel\Filesystem\join_paths;
use function realpath;

class WorkbenchServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        AboutCommand::add('Workbench', static fn (): array => array_filter([
            'Version' => InstalledVersions::isInstalled('hypervel/workbench')
                ? InstalledVersions::getPrettyVersion('hypervel/workbench')
                : null,
        ]));
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Testbench discovers the package's Workbench routes once the application has
        // booted. Loading after them lets a package fallback answer "/" before the
        // root fallback in this file.
        $this->app->booted(function (): void {
            $this->loadRoutesFrom((string) realpath(join_paths(__DIR__, '..', 'routes', 'workbench.php')));
        });

        // The session and the authenticated user are only available inside the web
        // group, so the middleware runs there and ahead of route authentication.
        $this->app->make(HttpKernel::class)
            ->appendMiddlewareToGroup('web', CatchDefaultRoute::class)
            ->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, CatchDefaultRoute::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\CreateSqliteDbCommand::class,
                Console\DropSqliteDbCommand::class,
                Console\PurgeSkeletonCommand::class,
                Console\SyncSkeletonCommand::class,
            ]);
        }
    }
}
