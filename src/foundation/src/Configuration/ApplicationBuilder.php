<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Configuration;

use Closure;
use Hypervel\Console\Application as Artisan;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Foundation\Http\HealthCheck;
use Hypervel\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Hypervel\Foundation\Support\Providers\EventServiceProvider as AppEventServiceProvider;
use Hypervel\Foundation\Support\Providers\RouteServiceProvider as AppRouteServiceProvider;
use Hypervel\Http\Middleware\PrefersJsonResponses;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Support\Facades\Route;
use RuntimeException;
use Throwable;
use WeakMap;

use function class_exists;
use function file_exists;
use function is_array;
use function is_callable;
use function is_file;
use function is_iterable;
use function is_null;
use function is_string;
use function realpath;

class ApplicationBuilder
{
    /**
     * The service providers that are marked for registration.
     *
     * @var array<string, bool>
     */
    protected array $pendingProviders = [];

    /**
     * Any additional routing callbacks that should be invoked while registering routes.
     *
     * @var array<int, callable>
     */
    protected array $additionalRoutingCallbacks = [];

    /**
     * Create a new application builder instance.
     */
    public function __construct(protected Application $app)
    {
    }

    /**
     * Register the standard kernel classes for the application.
     *
     * Re-registering the kernels replaces shared bindings and can discard
     * middleware or console configuration used by subsequent requests and
     * commands.
     *
     * @return $this
     */
    #[BootOnly]
    public function withKernels(): static
    {
        // Explicitly sharing the concrete kernels keeps one instance when they are
        // resolved directly, through other bindings, or with makeTransient().
        $this->app->singleton(\Hypervel\Foundation\Http\Kernel::class);

        $this->app->alias(
            \Hypervel\Foundation\Http\Kernel::class,
            \Hypervel\Contracts\Http\Kernel::class,
        );

        $this->app->singleton(\Hypervel\Foundation\Console\Kernel::class);

        $this->app->alias(
            \Hypervel\Foundation\Console\Kernel::class,
            \Hypervel\Contracts\Console\Kernel::class,
        );

        return $this;
    }

    /**
     * Register additional service providers.
     *
     * The provider list persists in a static property used when the
     * application registers its providers.
     *
     * @param array<int, string> $providers
     * @return $this
     */
    #[BootOrTestsOnly]
    public function withProviders(array $providers = [], bool $withBootstrapProviders = true): static
    {
        RegisterProviders::merge(
            $providers,
            $withBootstrapProviders
                ? $this->app->getBootstrapProvidersPath()
                : null
        );

        return $this;
    }

    /**
     * Register the core event service provider for the application.
     *
     * The discovery settings persist in static properties, and the provider
     * registers on the application for the worker lifetime.
     *
     * @param bool|iterable<int, string> $discover
     * @return $this
     */
    #[BootOnly]
    public function withEvents(iterable|bool $discover = true): static
    {
        if (is_iterable($discover)) {
            AppEventServiceProvider::setEventDiscoveryPaths($discover);
        }

        if ($discover === false) {
            AppEventServiceProvider::disableEventDiscovery();
        }

        if (! isset($this->pendingProviders[AppEventServiceProvider::class])) {
            $this->app->booting(function () {
                $this->app->register(AppEventServiceProvider::class);
            });
        }

        $this->pendingProviders[AppEventServiceProvider::class] = true;

        return $this;
    }

    /**
     * Register the broadcasting services for the application.
     *
     * The broadcast routes and channels register on the application for the
     * worker lifetime.
     *
     * @param array<string, mixed> $attributes
     * @return $this
     */
    #[BootOnly]
    public function withBroadcasting(string $channels, array $attributes = []): static
    {
        $this->app->booted(function () use ($channels, $attributes) {
            Broadcast::routes(! empty($attributes) ? $attributes : null);

            if (file_exists($channels)) {
                require $channels;
            }
        });

        return $this;
    }

    /**
     * Register the routing services for the application.
     *
     * The routes and their loading callback persist for the worker lifetime.
     *
     * @param null|array<int, string>|string $web
     * @param null|array<int, string>|string $api
     * @return $this
     */
    #[BootOnly]
    public function withRouting(
        ?Closure $using = null,
        array|string|null $web = null,
        array|string|null $api = null,
        ?string $commands = null,
        ?string $channels = null,
        ?string $health = null,
        string $apiPrefix = AppRouteServiceProvider::DEFAULT_API_PREFIX,
        ?callable $then = null,
    ): static {
        AppRouteServiceProvider::setApiPrefix($apiPrefix);

        if (is_null($using) && (is_string($web) || is_array($web) || is_string($api) || is_array($api) || is_string($health)) || is_callable($then)) {
            $using = $this->buildRoutingCallback($web, $api, $health, $apiPrefix, $then);

            if (is_string($health)) {
                PreventRequestsDuringMaintenance::except($health);
            }
        }

        AppRouteServiceProvider::loadRoutesUsing($using);

        $this->app->booting(function () {
            $this->app->register(AppRouteServiceProvider::class, force: true);
        });

        if (is_string($commands) && realpath($commands) !== false) {
            $this->withCommands([$commands]);
        }

        if (is_string($channels) && realpath($channels) !== false) {
            $this->withBroadcasting($channels);
        }

        return $this;
    }

    /**
     * Create the routing callback for the application.
     *
     * @param null|array<int, string>|string $web
     * @param null|array<int, string>|string $api
     */
    protected function buildRoutingCallback(
        array|string|null $web,
        array|string|null $api,
        ?string $health,
        string $apiPrefix,
        ?callable $then,
    ): Closure {
        return function () use ($web, $api, $health, $apiPrefix, $then) {
            if (is_string($api) || is_array($api)) {
                if (is_array($api)) {
                    foreach ($api as $apiRoute) {
                        if (realpath($apiRoute) !== false) {
                            Route::middleware('api')->prefix($apiPrefix)->group($apiRoute);
                        }
                    }
                } else {
                    Route::middleware('api')->prefix($apiPrefix)->group($api);
                }
            }

            if (is_string($health)) {
                Route::get($health, HealthCheck::class);
            }

            if (is_string($web) || is_array($web)) {
                if (is_array($web)) {
                    foreach ($web as $webRoute) {
                        if (realpath($webRoute) !== false) {
                            Route::middleware('web')->group($webRoute);
                        }
                    }
                } else {
                    Route::middleware('web')->group($web);
                }
            }

            foreach ($this->additionalRoutingCallbacks as $callback) {
                $callback();
            }

            // Laravel's Folio route registration and its withRouting(pages:) argument are omitted.

            if (is_callable($then)) {
                $then($this->app);
            }
        };
    }

    /**
     * Register the global middleware, middleware groups, and middleware aliases for the application.
     *
     * The middleware configuration applies to the shared kernels for the worker
     * lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function withMiddleware(?callable $callback = null): static
    {
        $this->app->afterResolving(HttpKernel::class, function ($kernel) use ($callback) {
            // AuthenticationRedirects supplies the login default when the application has a login route.
            $middleware = new Middleware;

            if (! is_null($callback)) {
                $callback($middleware);
            }

            $kernel->setGlobalMiddleware($middleware->getGlobalMiddleware());
            $kernel->setMiddlewareGroups($middleware->getMiddlewareGroups());
            $kernel->setMiddlewareAliases($middleware->getMiddlewareAliases());

            if ($priorities = $middleware->getMiddlewarePriority()) {
                $kernel->setMiddlewarePriority($priorities);
            }

            if ($priorityAppends = $middleware->getMiddlewarePriorityAppends()) {
                foreach ($priorityAppends as $newMiddleware => $after) {
                    $kernel->addToMiddlewarePriorityAfter($after, $newMiddleware);
                }
            }

            if ($priorityPrepends = $middleware->getMiddlewarePriorityPrepends()) {
                foreach ($priorityPrepends as $newMiddleware => $before) {
                    $kernel->addToMiddlewarePriorityBefore($before, $newMiddleware);
                }
            }
        });

        $this->app->afterResolving(ConsoleKernel::class, function () use ($callback) {
            if (! is_null($callback)) {
                $callback(new Middleware);
            }
        });

        return $this;
    }

    /**
     * Register additional Artisan commands with the application.
     *
     * The commands register on the shared console kernel for the worker
     * lifetime.
     *
     * @param array<int, string> $commands
     * @return $this
     */
    #[BootOnly]
    public function withCommands(array $commands = []): static
    {
        if (empty($commands)) {
            $commands = [$this->app->path('Console/Commands')];
        }

        $this->app->afterResolving(ConsoleKernel::class, static function (ConsoleKernel $kernel, Application $app) use ($commands): void {
            [$commands, $paths] = (new Collection($commands))->partition(fn ($command) => class_exists($command));
            [$routes, $paths] = $paths->partition(fn ($path) => is_file($path));

            $app->booted(static function () use ($kernel, $commands, $paths, $routes): void {
                $kernel->addCommands($commands->all());
                $kernel->addCommandPaths($paths->all());
                $kernel->addCommandRoutePaths($routes->all());
            });
        });

        return $this;
    }

    /**
     * Register the scheduled tasks for the application.
     *
     * The callback persists for the worker lifetime and configures the shared
     * schedule.
     *
     * @return $this
     */
    #[BootOnly]
    public function withSchedule(callable $callback): static
    {
        $scheduled = new WeakMap;
        $started = new WeakMap;

        $apply = static function (Schedule $schedule) use ($callback, $scheduled): void {
            $state = $scheduled[$schedule] ?? null;
            if ($state === true) {
                return;
            }
            if ($state === false) {
                throw new RuntimeException('A previous callback failed while configuring this schedule.');
            }

            // Mark before calling user code so repeated or overlapping Artisan starts
            // skip this callback, even while it is still adding events.
            $scheduled[$schedule] = true;
            try {
                $callback($schedule);
            } catch (Throwable $exception) {
                // A console cached during the callback can be reused without running this check again.
                $scheduled[$schedule] = false;
                throw $exception;
            }
        };

        $listener = static function (Schedule $schedule, Container $app) use ($apply, $started): void {
            // A clone inherits this listener before it loads its own console routes.
            if (isset($started[$app])) {
                $apply($schedule);
            }
        };

        Artisan::starting(static function (Artisan $artisan) use ($apply, $listener, $started): void {
            $app = $artisan->getHypervel();
            if (! isset($started[$app])) {
                $started[$app] = true;
                $app->afterResolving(Schedule::class, $listener);
            }

            if ($app->resolved(Schedule::class)) {
                $apply($app->make(Schedule::class));
            }
        });

        return $this;
    }

    /**
     * Register and configure the application's exception handler.
     *
     * The exception handler binding and resolution callback persist in the
     * application container and affect subsequent requests.
     *
     * @param null|(callable(Exceptions): mixed) $using
     * @return $this
     */
    #[BootOnly]
    public function withExceptions(?callable $using = null): static
    {
        // Share the concrete handler so callbacks registered on it reach the handler
        // resolved through the contract, other bindings, or makeTransient().
        $this->app->singleton(Handler::class);

        $this->app->alias(Handler::class, ExceptionHandler::class);

        if ($using !== null) {
            $this->app->afterResolving(
                Handler::class,
                fn ($handler) => $using(new Exceptions($handler)),
            );
        }

        return $this;
    }

    /**
     * Register an array of container bindings to be bound when the application is booting.
     *
     * The bindings persist on the application for the worker lifetime.
     *
     * @param array<string, null|Closure|string> $bindings
     * @return $this
     */
    #[BootOnly]
    public function withBindings(array $bindings): static
    {
        return $this->registered(function ($app) use ($bindings) {
            foreach ($bindings as $abstract => $concrete) {
                $app->bind($abstract, $concrete);
            }
        });
    }

    /**
     * Register an array of singleton container bindings to be bound when the application is booting.
     *
     * The bindings persist on the application for the worker lifetime.
     *
     * @param array<array-key, null|Closure|string> $singletons
     * @return $this
     */
    #[BootOnly]
    public function withSingletons(array $singletons): static
    {
        return $this->registered(function ($app) use ($singletons) {
            foreach ($singletons as $abstract => $concrete) {
                if (is_string($abstract)) {
                    $app->singleton($abstract, $concrete);
                } else {
                    $app->singleton($concrete);
                }
            }
        });
    }

    /**
     * Register an array of scoped singleton container bindings to be bound when the application is booting.
     *
     * The bindings persist on the application for the worker lifetime.
     *
     * @param array<array-key, null|Closure|string> $scopedSingletons
     * @return $this
     */
    #[BootOnly]
    public function withScopedSingletons(array $scopedSingletons): static
    {
        return $this->registered(function ($app) use ($scopedSingletons) {
            foreach ($scopedSingletons as $abstract => $concrete) {
                if (is_string($abstract)) {
                    $app->scoped($abstract, $concrete);
                } else {
                    $app->scoped($concrete);
                }
            }
        });
    }

    /**
     * Globally prefer JSON responses when the incoming "Accept" header is broad.
     *
     * The middleware joins the shared kernel's global stack for the worker
     * lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function prefersJsonResponses(bool $prefer = true): static
    {
        if (! $prefer) {
            return $this;
        }

        $this->app->booted(function (): void {
            $this->app->make(HttpKernel::class)->prependMiddleware(PrefersJsonResponses::class);
        });

        return $this;
    }

    /**
     * Register a callback to be invoked when the application's service providers are registered.
     *
     * The callback persists on the application for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function registered(callable $callback): static
    {
        $this->app->registered($callback);

        return $this;
    }

    /**
     * Register a callback to be invoked when the application is "booting".
     *
     * The callback persists on the application for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function booting(callable $callback): static
    {
        $this->app->booting($callback);

        return $this;
    }

    /**
     * Register a callback to be invoked when the application is "booted".
     *
     * The callback persists on the application for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function booted(callable $callback): static
    {
        $this->app->booted($callback);

        return $this;
    }

    /**
     * Get the application instance.
     */
    public function create(): Application
    {
        return $this->app;
    }
}
