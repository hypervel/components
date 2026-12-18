<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\Facade;
use Throwable;

trait BootsIsolatedApplications
{
    /**
     * @var null|list<class-string>
     */
    protected ?array $overridePackageProviders = null;

    /**
     * @var null|Closure(Application): void
     */
    protected ?Closure $isolatedEnvironment = null;

    /**
     * Boot an isolated application instance, optionally run assertions against it, and restore the outer test app.
     *
     * @param null|list<class-string> $providers
     * @param null|Closure(Application): void $configure
     * @param null|Closure(Application): void $callback
     */
    protected function withIsolatedApplication(
        ?array $providers = null,
        ?Closure $configure = null,
        ?Closure $callback = null,
    ): void {
        $previousConnectionResolver = Model::getConnectionResolver();
        $previousEventDispatcher = Model::getEventDispatcher();
        $isolatedApp = null;
        $failure = null;

        $this->overridePackageProviders = $providers;
        $this->isolatedEnvironment = $configure;

        try {
            $isolatedApp = $this->createApplication();

            if ($callback !== null) {
                $callback($isolatedApp);
            }
        } catch (Throwable $throwable) {
            $failure = $throwable;
        } finally {
            $this->overridePackageProviders = null;
            $this->isolatedEnvironment = null;

            if ($isolatedApp !== null) {
                $cleanupFailure = static::terminateAndFlushApplication($isolatedApp);

                if ($cleanupFailure !== null) {
                    $failure = Coroutine::preferCancellation($failure, $cleanupFailure);
                }
            }

            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
            Model::setConnectionResolver($previousConnectionResolver);
            Model::setEventDispatcher($previousEventDispatcher);
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
