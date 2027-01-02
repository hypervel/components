<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench;

use ErrorException;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Vite;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Exceptions\Handler;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use WeakReference;

use function gc_collect_cycles;
use function get_error_handler;
use function trigger_error;

class RefreshApplicationTest extends TestCase
{
    protected ?RuntimeException $bootstrapFailure = null;

    /**
     * Install the failing provider only for the replacement application.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        if ($this->bootstrapFailure === null) {
            return [];
        }

        $app->instance('test.refresh_failure', $this->bootstrapFailure);

        return [FailingRefreshApplicationProvider::class];
    }

    /**
     * Turn deprecations into exceptions on each boot.
     */
    protected function throwOnDeprecations(): void
    {
        $this->withoutDeprecationHandling();
    }

    #[DefineEnvironment('throwOnDeprecations')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testHelpersRestoreTheReplacementApplicationsServices(bool $reload): void
    {
        $this->withoutExceptionHandling()->withoutVite()->withoutDefer();

        if ($reload) {
            $this->withToken('previous')->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
            $this->withCookie('session', 'previous')->withUnencryptedCookie('theme', 'dark');
            $this->reloadApplication();
            $this->assertSame([], $this->defaultHeaders);
            $this->assertSame([], $this->prepareCookiesForRequest());
            $this->assertArrayNotHasKey('REMOTE_ADDR', $this->serverVariables);
        } else {
            $this->refreshApplication();
        }

        $report = static fn (): bool => trigger_error('Deprecated', E_USER_DEPRECATED);
        $this->assertThrows($report, ErrorException::class);
        $this->withDeprecationHandling();
        $this->assertTrue($report());
        $this->withoutDeprecationHandling();
        $this->assertThrows($report, ErrorException::class);

        $handler = app(ExceptionHandler::class);
        $vite = app(Vite::class);
        $callbacks = defer();
        $this->withExceptionHandling();
        $this->assertSame($handler, app(ExceptionHandler::class));
        $this->withoutExceptionHandling()->withoutVite()->withoutDefer();
        $this->withExceptionHandling()->withVite()->withDefer();
        $this->assertSame($handler, app(ExceptionHandler::class));
        $this->assertSame($vite, app(Vite::class));
        $this->assertSame($callbacks, defer());
    }

    /**
     * Disable exception rendering before providers boot.
     */
    protected function fakeExceptionsWithoutHandling(): void
    {
        Exceptions::fake();
        $this->withoutExceptionHandling();
    }

    #[DefineEnvironment('fakeExceptionsWithoutHandling')]
    public function testRestoresExceptionHandlerSavedDuringBoot(): void
    {
        $this->withExceptionHandling();

        $this->assertInstanceOf(Handler::class, Exceptions::handler());
    }

    public function testReloadReleasesThePreviousApplicationsErrorHandler(): void
    {
        $handler = WeakReference::create(get_error_handler());
        $this->withoutDeprecationHandling();
        $this->reloadApplication();
        gc_collect_cycles();

        $this->assertNull($handler->get());
    }

    public function testFailedRefreshRestoresContainerAndFacadesForTeardown(): void
    {
        $previousApplication = $this->app;
        $previousConfig = Config::getFacadeRoot();
        $handler = $this->app->make(ExceptionHandler::class);
        $vite = $this->app->make(Vite::class);
        $this->withoutExceptionHandling()->withoutVite();
        $this->bootstrapFailure = new RuntimeException('Replacement application failed to boot.');

        try {
            $this->refreshApplication();
            $this->fail('The replacement application must fail to boot.');
        } catch (RuntimeException $exception) {
            $this->assertSame($this->bootstrapFailure, $exception);
        }

        $this->assertSame($previousApplication, $this->app);
        $this->assertSame($previousApplication, Container::getInstance());
        $this->assertSame($previousApplication, Facade::getFacadeApplication());
        $this->assertSame($previousApplication, app());
        $this->assertSame($previousConfig, Config::getFacadeRoot());

        $this->withExceptionHandling()->withVite();
        $this->assertSame($handler, $this->app->make(ExceptionHandler::class));
        $this->assertSame($vite, $this->app->make(Vite::class));
    }
}

class FailingRefreshApplicationProvider extends ServiceProvider
{
    /**
     * Resolve a facade against the new application before failing its bootstrap.
     */
    public function boot(): void
    {
        Config::get('app.name');

        throw $this->app->make('test.refresh_failure');
    }
}
