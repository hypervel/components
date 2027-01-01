<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Attribute;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application as HypervelApplication;
use Hypervel\Routing\Router;
use Hypervel\Support\Env;
use Hypervel\Testbench\Attributes\DefineRoute;
use Hypervel\Testbench\Attributes\UsesVendor;
use Hypervel\Testbench\Features\TestingFeature;
use Hypervel\Testbench\Foundation\Bootstrap\SyncTestbenchCachedRoutes;
use Hypervel\Testing\ParallelTesting;
use Laravel\SerializableClosure\SerializableClosure;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_values;
use function getmypid;
use function hrtime;
use function Hypervel\Filesystem\join_paths;
use function Hypervel\Testbench\refresh_router_lookups;
use function Hypervel\Testbench\remote;
use function implode;
use function property_exists;
use function serialize;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function var_export;

trait HandlesRoutes
{
    use InteractsWithPHPUnit;
    use InteractsWithTestCase;

    /**
     * Whether Testbench routes have been synchronized for this test.
     */
    protected bool $syncTestbenchRoutesHasRun = false;

    /**
     * Whether route file cleanup has been registered for this test.
     */
    protected bool $testbenchRouteCleanupRegistered = false;

    /**
     * Whether defineCacheRoutes() is reloading the application to load cached routes.
     */
    protected bool $reloadingApplicationForCachedRoutes = false;

    /**
     * Route files written by this test instance.
     *
     * @var array<int, string>
     */
    protected array $testbenchRouteFiles = [];

    /**
     * Setup application routes.
     *
     * @internal
     */
    protected function setUpApplicationRoutes(ApplicationContract $app): void
    {
        if ($app->routesAreCached()) {
            return;
        }

        $router = $app->make(Router::class);

        TestingFeature::run(
            testCase: $this,
            default: function () use ($router) {
                $this->defineRoutes($router);

                $router->middleware('web')
                    ->group(fn ($router) => $this->defineWebRoutes($router));
            },
            attribute: fn () => $this->parseTestMethodAttributes($app, DefineRoute::class),
        );

        refresh_router_lookups($router);
    }

    /**
     * Define routes setup.
     *
     * @api
     */
    protected function defineRoutes(Router $router): void
    {
        // Define routes.
    }

    /**
     * Define web routes setup.
     *
     * @api
     */
    protected function defineWebRoutes(Router $router): void
    {
        // Define web routes.
    }

    /**
     * Define stash routes setup.
     *
     * @api
     */
    protected function defineStashRoutes(Closure|string $route): void
    {
        $this->defineCacheRoutes($route, false);
    }

    /**
     * Define cache routes setup.
     *
     * @api
     */
    protected function defineCacheRoutes(Closure|string $route, bool $cached = true): void
    {
        static::usesTestingFeature($attribute = new UsesVendor, Attribute::TARGET_METHOD);

        // Routes may be cached before setUp() creates the application.
        $app = $this->app ?? null;

        if (
            $app instanceof HypervelApplication
            && property_exists($this, 'setUpHasRun') /* @phpstan-ignore function.alreadyNarrowedType (not every class using this trait declares the property) */
            && $this->setUpHasRun === true
        ) {
            $attribute->beforeEach($app);
        }

        $files = new Filesystem;

        $basePath = static::applicationBasePath();

        if ($app instanceof HypervelApplication) {
            $cachedRoutesPath = $app->getCachedRoutesPath();
        } else {
            /** @var null|string $configuredCachedRoutesPath */
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (cache paths are read before configuration loads, as Application::normalizeCachePath() does)
            $configuredCachedRoutesPath = Env::get('APP_ROUTES_CACHE');

            $cachedRoutesPath = $configuredCachedRoutesPath === null
                ? join_paths($basePath, 'bootstrap', 'cache', 'routes-v7.php')
                : (str_starts_with($configuredCachedRoutesPath, '/')
                    ? $configuredCachedRoutesPath
                    : join_paths($basePath, $configuredCachedRoutesPath));
        }

        if ($route instanceof Closure) {
            $cached = false;
            /** @var string $serializeRoute */
            $serializeRoute = serialize(SerializableClosure::unsigned($route));
            $stub = $files->get(join_paths(__DIR__, 'Fixtures', 'routes.stub'));
            $route = str_replace('{{ routes }}', var_export($serializeRoute, true), $stub);
        }

        $routeFile = $this->testbenchRouteFilePath($basePath);
        $this->testbenchRouteFiles[] = $routeFile;

        $files->replace($routeFile, $route);
        $this->registerTestbenchRouteCleanup($files, $cachedRoutesPath);

        if ($cached === true) {
            remote('route:cache', ['APP_BASE_PATH' => $basePath])->mustRun();

            if (! $files->exists($cachedRoutesPath)) {
                throw new RuntimeException("Route cache file was not created at [{$cachedRoutesPath}].");
            }
        }

        if ($app instanceof HypervelApplication) {
            $this->reloadingApplicationForCachedRoutes = true;

            try {
                $this->reloadApplication();
            } finally {
                $this->reloadingApplicationForCachedRoutes = false;
                $this->syncTestbenchRoutesHasRun = false;

                $this->testbenchRouteCleanupRegistered = false;
                $this->registerTestbenchRouteCleanup($files, $cachedRoutesPath);
            }
        }

        if ($cached === false) {
            $this->syncTestbenchRoutes();
        }
    }

    /**
     * Synchronize Testbench routes.
     *
     * @internal
     */
    protected function syncTestbenchRoutes(): void
    {
        if ($this->syncTestbenchRoutesHasRun === true) {
            return;
        }

        $this->afterApplicationCreated(function (): void {
            (new SyncTestbenchCachedRoutes)->bootstrap($this->app);
        });

        $this->syncTestbenchRoutesHasRun = true;
    }

    /**
     * Register cleanup for route files and route cache written by this test.
     */
    protected function registerTestbenchRouteCleanup(Filesystem $files, string $cachedRoutesPath): void
    {
        if ($this->testbenchRouteCleanupRegistered === true) {
            return;
        }

        $this->beforeApplicationDestroyed(function () use ($files, $cachedRoutesPath): void {
            if ($this->reloadingApplicationForCachedRoutes === true) {
                return;
            }

            $failure = null;

            try {
                if ($files->exists($cachedRoutesPath) && ! $files->delete($cachedRoutesPath)) {
                    throw new RuntimeException("Unable to remove route cache [{$cachedRoutesPath}].");
                }
            } catch (Throwable $throwable) {
                $failure = $throwable;
            }

            try {
                $routeFiles = array_values(array_filter(
                    $this->testbenchRouteFiles,
                    static fn (string $routeFile): bool => $files->exists($routeFile),
                ));

                if ($routeFiles !== [] && ! $files->delete($routeFiles)) {
                    $survivors = array_values(array_filter(
                        $routeFiles,
                        static fn (string $routeFile): bool => $files->exists($routeFile),
                    ));

                    throw new RuntimeException(sprintf(
                        'Unable to remove Testbench route files [%s].',
                        implode(', ', $survivors),
                    ));
                }
            } catch (Throwable $throwable) {
                $failure = Coroutine::preferCancellation($failure, $throwable);
            }

            if ($failure !== null) {
                throw $failure;
            }
        });

        $this->testbenchRouteCleanupRegistered = true;
    }

    /**
     * Get a route file path owned by this test instance.
     */
    protected function testbenchRouteFilePath(string $basePath): string
    {
        $token = ParallelTesting::processToken() ?? 'default';

        return join_paths(
            $basePath,
            'routes',
            sprintf('testbench-%s-%s-%s.php', $token, getmypid(), hrtime(true))
        );
    }
}
