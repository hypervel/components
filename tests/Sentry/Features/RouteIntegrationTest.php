<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Hypervel\Routing\Router;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Sentry\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Sentry\Profiling\Profile;
use Sentry\Profiling\ProfilerInterface;

class RouteIntegrationTest extends TestCase
{
    /**
     * Define the test routes.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->group(['prefix' => 'sentry'], function (Router $router): void {
            $router->get('/ok', function (): string {
                return 'ok';
            });

            $router->get('/abort/{code}', function (string $code): never {
                abort((int) $code);
            });
        });

        foreach (['/horizon/api/stats', '/telescope/{view?}', '/horizontal'] as $uri) {
            $router->get($uri, function (): string {
                return 'ok';
            });
        }
    }

    #[DataProvider('developmentToolRouteDataProvider')]
    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsDroppedForDevelopmentToolRoutesByDefault(string $uri, int $expectedTransactionCount): void
    {
        $this->get($uri)->assertOk();

        $this->assertSentryTransactionCount($expectedTransactionCount);
    }

    /**
     * Provide development tool routes and how many transactions each records.
     */
    public static function developmentToolRouteDataProvider(): iterable
    {
        yield 'horizon' => ['/horizon/api/stats', 0];
        yield 'telescope' => ['/telescope', 0];
        // REMOVED: debugbar case; Hypervel has no Debugbar package.
        yield 'route only sharing the start of its name' => ['/horizontal', 1];
    }

    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsRecordedForRoute(): void
    {
        $this->get('/sentry/ok')->assertOk();

        $this->assertSentryTransactionCount(1);
    }

    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsRecordedForNotFound(): void
    {
        $this->get('/sentry/abort/404')->assertNotFound();

        $this->assertSentryTransactionCount(1);
    }

    #[DefineEnvironment('envSamplingAllTransactions')]
    public function testTransactionIsDroppedForUndefinedRoute(): void
    {
        $this->get('/sentry/non-existent-route')->assertNotFound();

        $this->assertSentryTransactionCount(0);
    }

    public function testProfilerIsReleasedForUndefinedRoute(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.profiles_sample_rate' => 1.0,
            'sentry.profiler_factory' => static fn (): ProfilerInterface => new RouteIntegrationTestProfiler,
        ]);

        RouteIntegrationTestProfiler::$released = false;

        try {
            $this->get('/sentry/non-existent-route')->assertNotFound();

            $this->assertSentryTransactionCount(0);
            $this->assertTrue(RouteIntegrationTestProfiler::$released);
        } finally {
            RouteIntegrationTestProfiler::$released = false;
        }
    }
}

class RouteIntegrationTestProfiler implements ProfilerInterface
{
    public static bool $released = false;

    /**
     * Start profiling.
     */
    public function start(): void
    {
    }

    /**
     * Stop profiling.
     */
    public function stop(): void
    {
    }

    /**
     * Return the captured profile.
     */
    public function getProfile(): ?Profile
    {
        return null;
    }

    /**
     * Mark the profiler as released when garbage-collected.
     */
    public function __destruct()
    {
        self::$released = true;
    }
}
