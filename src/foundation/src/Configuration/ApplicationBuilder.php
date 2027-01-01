<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Configuration;

use Closure;
use Hypervel\Broadcasting\BroadcastManager;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Foundation\Http\HealthCheck;
use Hypervel\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Hypervel\Foundation\Support\Providers\EventServiceProvider as AppEventServiceProvider;
use Hypervel\Http\Middleware\PrefersJsonResponses;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;

use function class_exists;
use function func_num_args;
use function is_dir;
use function is_file;
use function is_string;

class ApplicationBuilder
{
    /**
     * The service providers that are marked for registration.
     *
     * @var array<string, bool>
     */
    protected array $pendingProviders = [];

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
     * Each call adds providers and determines whether to load the bootstrap file.
     *
     * @param array<int, class-string> $providers
     * @return $this
     */
    #[BootOrTestsOnly]
    public function withProviders(array $providers = [], bool $withBootstrapProviders = true): static
    {
        $this->app->make(RegisterProviders::class)->merge(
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
     * @param bool|iterable<int, string> $discover
     * @return $this
     */
    #[BootOnly]
    public function withEvents(iterable|bool $discover = true): static
    {
        $this->app->make(DiscoverEvents::class)->configure($discover);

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
        $this->app->booted(static function (Application $app) use ($channels, $attributes): void {
            $app->make(BroadcastManager::class)->routes($attributes);
            require $channels;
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
        string $apiPrefix = Routing::DEFAULT_API_PREFIX,
        ?callable $then = null,
    ): static {
        if ($web !== null || $api !== null || $health !== null || $then !== null) {
            if ($using !== null) {
                throw new InvalidArgumentException('Register HTTP routes with either using or web, api, health and then.');
            }

            $using = $this->buildRoutingCallback($web, $api, $health, $apiPrefix, $then);
        }

        $this->app->make(Routing::class)->configure($using, $apiPrefix);

        if ($health !== null) {
            PreventRequestsDuringMaintenance::except($health);
        }

        if ($commands !== null) {
            $this->app->afterResolving(ConsoleKernel::class, static function (ConsoleKernel $kernel) use ($commands): void {
                $kernel->addCommandRoutePaths([$commands]);
            });
        }

        if ($channels !== null) {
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
        return function (Router $router) use ($web, $api, $health, $apiPrefix, $then): void {
            if ($api !== null) {
                $router->group(['middleware' => 'api', 'prefix' => $apiPrefix], $api);
            }

            if ($health !== null) {
                $router->get($health, HealthCheck::class);
            }

            if ($web !== null) {
                $router->group(['middleware' => 'web'], $web);
            }

            if ($then !== null) {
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
        if ($callback !== null) {
            $callback($this->app->make(Middleware::class));
        }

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
        $this->app->afterResolving(ConsoleKernel::class, static function (ConsoleKernel $kernel, Application $app) use ($commands): void {
            $directories = $commands === [] ? [$app->path('Console/Commands')] : [];
            $classes = $files = [];

            foreach ($commands as $command) {
                if (class_exists($command)) {
                    $classes[] = $command;
                } elseif (is_file($command)) {
                    $files[] = $command;
                } elseif (is_dir($command)) {
                    $directories[] = $command;
                } else {
                    throw new InvalidArgumentException("Command class, directory or route file [{$command}] does not exist.");
                }
            }

            $kernel->addCommands($classes);
            $kernel->addCommandPaths($directories);
            $kernel->addCommandRoutePaths($files);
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
        $this->app->afterResolving(Schedule::class, static function (Schedule $schedule) use ($callback): void {
            $schedule->configureUsing($callback);
        });

        if ($this->app->resolvedShared(Schedule::class)) {
            $this->app->make(Schedule::class)->configureUsing($callback);
        }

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
    public function prefersJsonResponses(): static
    {
        if (func_num_args() !== 0) {
            throw new InvalidArgumentException('Call prefersJsonResponses() without arguments or omit the call to keep the default.');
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
     * Finish wiring the application before either kernel starts.
     */
    public function create(): Application
    {
        // Share the concrete handler so callbacks registered on it reach the handler
        // resolved through the contract, other bindings, or makeTransient().
        $this->app->singleton(Handler::class);
        $this->app->alias(Handler::class, ExceptionHandler::class);

        $this->app->afterResolving(HttpKernel::class, static function (HttpKernel $kernel, Application $app): void {
            $middleware = $app->make(Middleware::class);
            $kernel->setGlobalMiddleware($middleware->getGlobalMiddleware());
            $kernel->setMiddlewareGroups($middleware->getMiddlewareGroups());
            $kernel->setMiddlewareAliases($middleware->getMiddlewareAliases());

            if ($priorities = $middleware->getMiddlewarePriority()) {
                $kernel->setMiddlewarePriority($priorities);
            }

            foreach ($middleware->getMiddlewarePriorityAppends() as $newMiddleware => $after) {
                $kernel->addToMiddlewarePriorityAfter($after, $newMiddleware);
            }

            foreach ($middleware->getMiddlewarePriorityPrepends() as $newMiddleware => $before) {
                $kernel->addToMiddlewarePriorityBefore($before, $newMiddleware);
            }
        });

        return $this->app;
    }
}
