<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Closure;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\BootProviders;
use Hypervel\Foundation\Bootstrap\HandleExceptions as FoundationHandleExceptions;
use Hypervel\Foundation\Bootstrap\LoadConfiguration as FoundationLoadConfiguration;
use Hypervel\Foundation\Bootstrap\LoadEnvironmentVariables;
use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Foundation\Configuration\ApplicationBuilder;
use Hypervel\Foundation\Support\Providers\EventServiceProvider;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Foundation\Testing\TestCase as FoundationTestCase;
use Hypervel\Http\Request;
use Hypervel\RateLimiter\Limit;
use Hypervel\Routing\Router;
use Hypervel\Support\Composer;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\RateLimiter;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\UndefinedValue;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\RequiresEnv;
use Hypervel\Testbench\Attributes\RequiresHypervel;
use Hypervel\Testbench\Attributes\ResolvesHypervel;
use Hypervel\Testbench\Attributes\UsesFrameworkConfiguration;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithEnv;
use Hypervel\Testbench\Bootstrap\HandleExceptions as TestbenchHandleExceptions;
use Hypervel\Testbench\Bootstrap\LoadConfiguration as TestbenchLoadConfiguration;
use Hypervel\Testbench\Bootstrap\LoadConfigurationWithWorkbench;
use Hypervel\Testbench\Features\TestingFeature;
use Hypervel\Testbench\Foundation\Bootstrap\LoadEnvironmentVariablesFromArray;
use Hypervel\Testbench\Foundation\Bootstrap\SyncDatabaseEnvironmentVariables;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\Foundation\PackageManifest;
use Hypervel\Testing\ParallelTesting;
use Throwable;

use function array_find_key;
use function array_splice;
use function array_values;
use function count;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function getenv;
use function Hypervel\Testbench\after_resolving;
use function Hypervel\Testbench\default_skeleton_path;
use function Hypervel\Testbench\package_path;
use function Hypervel\Testbench\refresh_router_lookups;
use function is_string;
use function method_exists;
use function putenv;
use function str_starts_with;

/**
 * @property null|bool $enablesPackageDiscoveries
 * @property null|bool $loadEnvironmentVariables
 */
trait CreatesApplication
{
    use InteractsWithParallelDatabase;
    use InteractsWithWorkbench;
    use WithHypervelBootstrapFile;

    /**
     * Get the base path for the application.
     *
     * @api
     */
    public static function applicationBasePath(): string
    {
        return static::applicationBasePathUsingWorkbench() ?? (default_skeleton_path() ?: '');
    }

    /**
     * Ignore package discovery from.
     *
     * @api
     *
     * @return array<int, string>
     */
    public function ignorePackageDiscoveriesFrom(): array
    {
        return $this->ignorePackageDiscoveriesFromUsingWorkbench() ?? ['*'];
    }

    /**
     * Resolve the application's base path.
     *
     * @internal
     */
    protected function getApplicationBasePath(): string
    {
        return static::applicationBasePath();
    }

    /**
     * Get package providers.
     *
     * @api
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return $this->getPackageProvidersUsingWorkbench($app) ?? [];
    }

    /**
     * Get package bootstrappers.
     *
     * @api
     *
     * @return array<int, class-string>
     */
    protected function getPackageBootstrappers(ApplicationContract $app): array
    {
        return $this->getPackageBootstrappersUsingWorkbench($app) ?? [];
    }

    /**
     * Get application providers.
     *
     * Override in test classes to filter the default provider list before
     * registration. For example, to remove SessionServiceProvider.
     *
     * @api
     *
     * @return array<int, class-string>
     */
    protected function getApplicationProviders(ApplicationContract $app): array
    {
        return $app->make('config')->array('app.providers');
    }

    /**
     * Get the application timezone.
     *
     * @api
     */
    protected function getApplicationTimezone(ApplicationContract $app): ?string
    {
        return $app->make('config')->nullableString('app.timezone', null);
    }

    /**
     * Override application providers.
     *
     * Return a map of provider class names to replacements. Set a provider
     * to `false` to remove it entirely, or to another class name to replace it.
     *
     * @api
     *
     * @return array<class-string, class-string|false>
     */
    protected function overrideApplicationProviders(ApplicationContract $app): array
    {
        return [];
    }

    /**
     * Override application bindings.
     *
     * @api
     *
     * @return array<class-string|string, class-string|string>
     */
    protected function overrideApplicationBindings(ApplicationContract $app): array
    {
        return [];
    }

    /**
     * Define environment setup.
     *
     * Override in subclasses to modify config before providers boot.
     * This is where test classes set database drivers, cache stores, etc.
     *
     * @api
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        // Override in subclass.
    }

    /**
     * Create the application instance.
     *
     * @internal
     */
    public function createApplication(): ApplicationContract
    {
        $this->configureParallelCachePaths();

        $app = $this->resolveApplication();
        $originalTimezone = date_default_timezone_get();
        $timezoneRestored = false;
        $restoreTimezone = static function () use (&$timezoneRestored, $originalTimezone): void {
            if (! $timezoneRestored) {
                date_default_timezone_set($originalTimezone);
                $timezoneRestored = true;
            }
        };

        if ($this->isRunningTestCase() && method_exists($this, 'beforeApplicationDestroyed')) {
            $this->beforeApplicationDestroyed($restoreTimezone);
        }

        $previousApplication = $this->app ?? null;

        // Environment hooks use test helpers before refreshApplication() receives the new app.
        if ($this instanceof FoundationTestCase) {
            $this->app = $app;
        }

        try {
            $this->resolveApplicationFacades($app);
            $this->resolveApplicationResolvingCallback($app);

            if ($this instanceof FoundationTestCase) {
                $this->prepareTestApplication($app);
            }

            $this->resolveApplicationBindings($app);
            $this->resolveApplicationExceptionHandler($app);
            $this->resolveApplicationConsoleKernel($app);
            $this->prepareApplicationEnvironment($app);
            $app->beforeBootstrapping(FoundationLoadConfiguration::class, $this->prepareApplicationConfiguration(...));
            $app->afterBootstrapping(FoundationLoadConfiguration::class, function (ApplicationContract $app): void {
                $this->resolveApplicationConfiguration($app);
                $this->resolveApplicationCore($app);
                $this->resolveApplicationHttpKernel($app);
            });
            $app->beforeBootstrapping(BootProviders::class, $this->prepareProviderBoot(...));
            $app->make(KernelContract::class)->bootstrap();

            if ($bootstrappers = $this->getPackageBootstrappers($app)) {
                $app->bootstrapWith($bootstrappers);
            }

            $this->refreshApplicationRouteNameLookups($app);
        } catch (Throwable $exception) {
            static::terminateAndFlushApplication($app);
            $restoreTimezone();

            throw $exception;
        } finally {
            if ($this instanceof FoundationTestCase) {
                if ($previousApplication === null) {
                    $this->forgetTestApplication();
                } else {
                    $this->app = $previousApplication;
                }
            }
        }

        return $app;
    }

    /**
     * Create the default application implementation.
     *
     * @internal
     */
    protected function resolveDefaultApplication(): Application
    {
        $app = (new ApplicationBuilder(new Application($this->getApplicationBasePath())))
            ->withProviders()
            ->withMiddleware()
            ->withCommands()
            ->create();

        // Modules have their listeners discovered by the application's event provider.
        $app->booting(static function () use ($app): void {
            if ($app->make(ModuleRegistry::class)->enabled() !== []) {
                $app->register(EventServiceProvider::class);
            }
        });

        return $app;
    }

    /**
     * Resolve the application instance.
     *
     * @api
     */
    protected function resolveApplication(): ApplicationContract
    {
        $bootstrapFile = $this->applicationBootstrapFile
            ??= $this->getApplicationBootstrapFile('app.php');

        if (is_string($bootstrapFile)) {
            $APP_BASE_PATH = $this->getApplicationBasePath();

            /** @var ApplicationContract $app */
            $app = require $bootstrapFile;

            return $app;
        }

        return $this->resolveDefaultApplication();
    }

    /**
     * Resolve application resolving callback.
     */
    protected function resolveApplicationResolvingCallback(ApplicationContract $app): void
    {
        $app->bind(
            FoundationLoadConfiguration::class,
            static::usesTestingConcern() && ! static::usesTestingConcern(WithWorkbench::class)
                ? TestbenchLoadConfiguration::class
                : LoadConfigurationWithWorkbench::class
        );

        if ($this->isRunningTestCase()) {
            $app->bind(FoundationHandleExceptions::class, TestbenchHandleExceptions::class);
        }

        PackageManifest::swap($app, $this);
    }

    /**
     * Resolve application facades implementation.
     */
    protected function resolveApplicationFacades(ApplicationContract $app): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    /**
     * Resolve application bindings.
     *
     * @internal
     */
    protected function resolveApplicationBindings(ApplicationContract $app): void
    {
        foreach ($this->overrideApplicationBindings($app) as $original => $replacement) {
            $app->bind($original, $replacement);
        }
    }

    /**
     * Resolve application HTTP exception handler.
     *
     * @api
     */
    protected function resolveApplicationExceptionHandler(ApplicationContract $app): void
    {
        $app->singleton(ExceptionHandlerContract::class, $this->applicationExceptionHandlerUsingWorkbench($app));
    }

    /**
     * Resolve application core environment.
     *
     * @internal
     */
    protected function resolveApplicationCore(ApplicationContract $app): void
    {
        if ($this->isRunningTestCase()) {
            $app->detectEnvironment(static fn () => 'testing');
        }
    }

    /**
     * Resolve application environment variables.
     *
     * @internal
     */
    protected function prepareApplicationEnvironment(ApplicationContract $app): void
    {
        if (! ($this->loadEnvironmentVariables ?? false)) {
            $app->instance(LoadEnvironmentVariables::class, new LoadEnvironmentVariablesFromArray([]));
            if ($this->isRunningTestCase() && method_exists($this, 'beforeApplicationDestroyed')) {
                $this->beforeApplicationDestroyed($this->maskInheritedApplicationEnvironment());
            }
        }

        $app->afterBootstrapping(LoadEnvironmentVariables::class, function (ApplicationContract $app): void {
            TestingFeature::run(
                testCase: $this,
                attribute: function () use ($app): void {
                    $callbacks = $this->parseTestMethodAttributes($app, WithEnv::class);
                    $this->beforeApplicationDestroyed(static function () use ($callbacks): void {
                        $callbacks->reverse()->handle();
                    });

                    $this->parseTestMethodAttributes($app, RequiresEnv::class);
                    $this->parseTestMethodAttributes($app, RequiresHypervel::class);
                },
            );
        });
    }

    /**
     * Make a relative COMPOSER_VENDOR_DIR from the application environment absolute.
     *
     * Child processes such as the skeleton's artisan resolve a relative value against
     * their own base path rather than the package root. Bootstrapper already exported
     * an inherited value; rewriting a loaded one through the repository keeps its
     * putenv setting and restoration.
     *
     * @internal
     */
    protected function resolveApplicationComposerVendorDirectory(): void
    {
        $repository = Env::getRepository();
        $vendorPath = $repository->get('COMPOSER_VENDOR_DIR');

        if ($vendorPath === null || $vendorPath === '' || str_starts_with($vendorPath, '/')) {
            return;
        }

        $vendorPath = Composer::vendorPath(package_path());

        $repository->clear('COMPOSER_VENDOR_DIR');
        $repository->set('COMPOSER_VENDOR_DIR', $vendorPath);
    }

    /**
     * Mask inherited framework APP_ENV for Testbench applications that opt out of loading env files.
     *
     * The framework suite forces APP_ENV=testing globally via phpunit.xml.dist.
     * Tests that disable environment loading should instead use the configuration
     * defaults unless they explicitly provided APP_ENV or package-tester mode is enabled.
     *
     * @return Closure(): void
     */
    protected function maskInheritedApplicationEnvironment(): Closure
    {
        if (Env::has('TESTBENCH_PACKAGE_TESTER') || $this->hasConfiguredApplicationEnvironmentVariable('APP_ENV')) {
            return static fn (): null => null;
        }

        $originalServerValue = $_SERVER['APP_ENV'] ?? new UndefinedValue;
        $originalEnvironmentValue = $_ENV['APP_ENV'] ?? new UndefinedValue;
        $originalProcessValue = getenv('APP_ENV');

        unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);

        putenv('APP_ENV');

        return static function () use ($originalServerValue, $originalEnvironmentValue, $originalProcessValue): void {
            if ($originalServerValue instanceof UndefinedValue) {
                unset($_SERVER['APP_ENV']);
            } else {
                $_SERVER['APP_ENV'] = $originalServerValue;
            }

            if ($originalEnvironmentValue instanceof UndefinedValue) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $originalEnvironmentValue;
            }

            if ($originalProcessValue === false) {
                putenv('APP_ENV');
            } else {
                putenv("APP_ENV={$originalProcessValue}");
            }
        };
    }

    /**
     * Determine if the current test explicitly configured an environment variable.
     */
    protected function hasConfiguredApplicationEnvironmentVariable(string $key): bool
    {
        return $this->resolvePhpUnitAttributes()
            ->flatten()
            ->contains(
                static fn ($instance) => $instance instanceof WithEnv && $instance->key === $key
            );
    }

    /**
     * Resolve application HTTP kernel implementation.
     *
     * @api
     */
    protected function resolveApplicationHttpKernel(ApplicationContract $app): void
    {
        $app->singleton(HttpKernelContract::class, $this->applicationHttpKernelUsingWorkbench($app));
    }

    /**
     * Resolve application console kernel implementation.
     *
     * @api
     */
    protected function resolveApplicationConsoleKernel(ApplicationContract $app): void
    {
        $app->singleton(KernelContract::class, $this->applicationConsoleKernelUsingWorkbench($app));
    }

    private function prepareApplicationConfiguration(ApplicationContract $app): void
    {
        $this->resolveApplicationComposerVendorDirectory();

        TestingFeature::run(
            testCase: $this,
            attribute: function () use ($app) {
                $this->parseTestMethodAttributes($app, ResolvesHypervel::class); /* @phpstan-ignore method.notFound (provided by HandlesAttributes, which TestingFeature::run() checks) */
                $this->parseTestMethodAttributes($app, UsesFrameworkConfiguration::class); /* @phpstan-ignore method.notFound (provided by HandlesAttributes, which TestingFeature::run() checks) */
            },
        );
    }

    /** @internal */
    protected function resolveApplicationConfiguration(ApplicationContract $app): void
    {
        $app->make(SyncDatabaseEnvironmentVariables::class)->bootstrap($app);

        if (($applicationTimezone = $this->getApplicationTimezone($app)) !== null) {
            $app->make('config')->set('app.timezone', $applicationTimezone);
            date_default_timezone_set($applicationTimezone);
        }

        TestingFeature::run(
            testCase: $this,
            attribute: fn () => $this->parseTestMethodAttributes($app, WithConfig::class), /* @phpstan-ignore method.notFound (provided by HandlesAttributes, which TestingFeature::run() checks) */
        );

        $this->configureParallelDatabaseName($app);

        $registration = $app->make(RegisterProviders::class);
        if ($this->usesTestbenchDefaultSkeleton()) {
            $providerFile = $this->getApplicationBootstrapFile('providers.php');
            if (is_string($providerFile)) {
                $registration->merge([], $providerFile);
            }
        }

        $providers = $this->getApplicationProviders($app);
        $packages = $this->getPackageProviders($app);
        if ($packages !== []) {
            // Cached configuration already contains the app's bootstrap providers.
            $providers = array_values($providers);
            $firstApp = array_find_key($providers, static fn (string $provider): bool => ! str_starts_with($provider, 'Hypervel\\'));
            array_splice($providers, $firstApp ?? count($providers), 0, $packages);
        }
        $app->make('config')->set('app.providers', $providers);

        $overrides = $this->overrideApplicationProviders($app);
        $registration->configureUsing(static function (array $providers) use ($overrides): array {
            $result = [];
            foreach ($providers as $provider) {
                $replacement = $overrides[$provider] ?? $provider;
                if ($replacement !== false) {
                    $result[] = $replacement;
                }
            }

            return $result;
        });

        if ($this instanceof FoundationTestCase) {
            $app->make(ParallelTesting::class)->configureCompiledViews();
        }
    }

    private function prepareProviderBoot(ApplicationContract $app): void
    {
        TestingFeature::run(
            testCase: $this,
            default: fn () => $this->defineEnvironment($app),
            attribute: fn () => $this->parseTestMethodAttributes($app, DefineEnvironment::class), /* @phpstan-ignore method.notFound (provided by HandlesAttributes, which TestingFeature::run() checks) */
        );

        $this->resolveApplicationRateLimiting($app);

        if (static::usesTestingConcern(WithWorkbench::class)) {
            $this->bootDiscoverRoutesForWorkbench($app); /* @phpstan-ignore method.notFound (provided by WithWorkbench, checked above) */
        }

        // Keep this after proxy generation because resolving db loads classes an aspect
        // may target, and before provider boot so boot queries use the testing resolver.
        // It caches connections statically to prevent pool exhaustion. Remote subprocesses
        // (e.g. queue:work) need the real pool resolver for proper coroutine lifecycle.
        // Foundation's base test case installs the same binding independently.
        if ($this->isRunningTestCase()) {
            $app->singleton('db.resolver', DatabaseConnectionResolver::class);
            Model::setConnectionResolver($app->make('db'));
        }
    }

    /**
     * Refresh route name lookups now and whenever the URL generator is resolved.
     *
     * Route names set via fluent ->name() after RouteCollection::add() are not
     * indexed until refreshNameLookups() rebuilds the lookup table. This method
     * ensures names are refreshed both immediately and lazily — the after_resolving
     * callback catches routes defined inside test methods (after boot) by firing
     * whenever app('url') is resolved.
     *
     * @internal
     */
    protected function refreshApplicationRouteNameLookups(ApplicationContract $app): void
    {
        /** @var Router $router */
        $router = $app->make('router');

        refresh_router_lookups($router);

        after_resolving($app, 'url', static function () use ($router): void {
            refresh_router_lookups($router);
        });
    }

    /**
     * Resolve application rate limiting configuration.
     *
     * @api
     */
    protected function resolveApplicationRateLimiting(ApplicationContract $app): void
    {
        // The limiter resolves independently of the cache store, which may never load.
        // Keep an api limiter the test has already defined in defineEnvironment().
        if (RateLimiter::limiter('api') === null) {
            RateLimiter::for(
                'api',
                static fn (Request $request): Limit => Limit::perMinute(60)->by($request->user()?->getAuthIdentifier() ?? $request->ip())
            );
        }
    }

    /**
     * Configure worker-specific cache paths for parallel testing.
     *
     * When running under ParaTest, each worker gets a unique route cache
     * path to prevent filesystem races. Without this, one worker's
     * defineCacheRoutes() writes a shared cache file that causes other
     * workers' routesAreCached() to return true, skipping route setup.
     */
    protected function configureParallelCachePaths(): void
    {
        $token = $this->paraTestWorkerToken();

        if ($token === null) {
            return;
        }

        $_SERVER['APP_ROUTES_CACHE'] = "cache/routes-v7-test-{$token}.php";
    }

    /**
     * Get the current ParaTest worker token before the application exists.
     *
     * This reads the raw runtime arrays because cached route setup may run
     * before parent::setUp(), when no application or ParallelTesting service
     * has been created yet.
     */
    protected function paraTestWorkerToken(): ?string
    {
        return ParallelTesting::processToken();
    }

    /**
     * Terminate and flush an application, returning any cleanup failure.
     */
    protected static function terminateAndFlushApplication(ApplicationContract $app): ?Throwable
    {
        $failure = null;

        try {
            $app->terminate();
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        FoundationHandleExceptions::release($app);

        try {
            $app->flush();
        } catch (Throwable $throwable) {
            $failure = Coroutine::preferCancellation($failure, $throwable);
        }

        return $failure;
    }
}
