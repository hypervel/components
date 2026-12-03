<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Closure;
use Composer\Autoload\ClassLoader;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Application as ConsoleApplicationContract;
use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Foundation\CachesConfiguration;
use Hypervel\Contracts\Foundation\CachesRoutes;
use Hypervel\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Contracts\Translation\Translator as TranslatorContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Events\EventServiceProvider;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Configuration\ApplicationBuilder;
use Hypervel\Foundation\Events\LocaleUpdated;
use Hypervel\Log\Context\ContextServiceProvider;
use Hypervel\Log\LogServiceProvider;
use Hypervel\Routing\RoutingServiceProvider;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Env;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use JsonException;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use UnitEnum;

use function Hypervel\Filesystem\join_paths;
use function Hypervel\Support\enum_value;

class Application extends Container implements ApplicationContract, CachesConfiguration, CachesRoutes
{
    use Macroable;

    /**
     * The Hypervel framework version.
     */
    public const string VERSION = '0.4';

    /**
     * The base path for the Hypervel installation.
     */
    protected ?string $basePath = null;

    /**
     * The path to the bootstrap directory.
     */
    protected string $bootstrapPath = '';

    /**
     * The custom storage path defined by the developer.
     */
    protected ?string $storagePath = null;

    /**
     * The custom application "app" path defined by the developer.
     */
    protected ?string $appPath = null;

    /**
     * The custom configuration path defined by the developer.
     */
    protected ?string $configPath = null;

    /**
     * The custom database path defined by the developer.
     */
    protected ?string $databasePath = null;

    /**
     * The custom language file path defined by the developer.
     */
    protected ?string $langPath = null;

    /**
     * The custom public path defined by the developer.
     */
    protected ?string $publicPath = null;

    /**
     * The custom environment path defined by the developer.
     */
    protected ?string $environmentPath = null;

    /**
     * The environment file to load during bootstrapping.
     */
    protected ?string $environmentFile = null;

    /**
     * The prefixes that indicate an absolute cache path.
     *
     * @var string[]
     */
    protected array $absoluteCachePathPrefixes = ['/'];

    /**
     * Indicates if the framework's base configuration should be merged.
     */
    protected bool $mergeFrameworkConfiguration = true;

    /**
     * The application builder class.
     *
     * @var class-string<ApplicationBuilder>
     */
    protected static string $applicationBuilder = ApplicationBuilder::class;

    /**
     * Indicates if the application has been bootstrapped before.
     */
    protected bool $hasBeenBootstrapped = false;

    /**
     * Indicates if the application is running in the console.
     */
    protected ?bool $isRunningInConsole = null;

    /**
     * Indicates if the application has "booted".
     */
    protected bool $booted = false;

    private bool $bootInProgress = false;

    /**
     * The array of booting callbacks.
     *
     * @var callable[]
     */
    protected array $bootingCallbacks = [];

    /**
     * The array of booted callbacks.
     *
     * @var callable[]
     */
    protected array $bootedCallbacks = [];

    /**
     * Work waiting for provider boot and all booted callbacks to finish.
     *
     * @var null|array<int, Closure(): void>
     */
    private ?array $afterBootCallbacks = null;

    /**
     * Cleanup for instances provisionally published during boot.
     *
     * @var null|list<Closure(): void>
     */
    private ?array $bootFailureCallbacks = null;

    /**
     * Resolution listeners configured for this application and inherited by its clones.
     *
     * @var array<int, array{listener: Closure, attached: bool}>
     */
    private array $ownedResolvingListeners = [];

    /**
     * The array of terminating callbacks.
     *
     * @var array<callable|string>
     */
    protected array $terminatingCallbacks = [];

    /**
     * The array of registered callbacks.
     *
     * @var callable[]
     */
    protected array $registeredCallbacks = [];

    /**
     * All of the registered service providers.
     *
     * @var array<string, ServiceProvider>
     */
    protected array $serviceProviders = [];

    /**
     * The names of the loaded service providers.
     */
    protected array $loadedProviders = [];

    /**
     * The application namespace.
     */
    protected ?string $namespace;

    public function __construct(?string $basePath = null)
    {
        $this->checkEnvironment();

        if ($basePath) {
            $this->setBasePath($basePath);
        }

        $this->registerBaseBindings();
        $this->registerBaseServiceProviders();
        $this->registerCoreContainerAliases();
    }

    /**
     * Check that the runtime environment is properly configured.
     */
    protected function checkEnvironment(): void
    {
        if (! extension_loaded('swoole')) {
            throw new RuntimeException('Hypervel requires the Swoole extension. OpenSwoole is not supported.');
        }

        if (filter_var(ini_get('swoole.use_shortname'), FILTER_VALIDATE_BOOLEAN)) {
            throw new RuntimeException(
                'Swoole short function names must be disabled. Set swoole.use_shortname=Off in your php.ini.'
            );
        }

        if (! defined('SWOOLE_SSL')) {
            throw new RuntimeException('Swoole must be built with OpenSSL support. Rebuild it with --enable-openssl.');
        }

        // @phpstan-ignore identical.alwaysFalse (SWOOLE_HOOK_ALL omits the native cURL hook when Swoole is built without cURL support.)
        if ((SWOOLE_HOOK_ALL & SWOOLE_HOOK_NATIVE_CURL) === 0) {
            throw new RuntimeException('Swoole must be built with native cURL support. Rebuild it with --enable-swoole-curl.');
        }
    }

    /**
     * Configure and create a new application builder instance.
     *
     * The builder's provider list persists in a static property used when the
     * application registers its providers.
     */
    #[BootOnly]
    public static function configure(?string $basePath = null): ApplicationBuilder
    {
        $basePath = match (true) {
            is_string($basePath) => $basePath,
            default => static::inferBasePath(),
        };

        return (new static::$applicationBuilder(new static($basePath)))
            ->withKernels()
            ->withEvents()
            ->withCommands()
            ->withProviders();
    }

    /**
     * Infer the application's base directory from the environment.
     *
     * Precedence is $_ENV, $_SERVER, Env repository, then Composer. Hypervel
     * checks $_SERVER and Env so test helpers and worker environments can
     * provide APP_BASE_PATH without writing to $_ENV.
     */
    public static function inferBasePath(): string
    {
        return match (true) {
            isset($_ENV['APP_BASE_PATH']) => $_ENV['APP_BASE_PATH'],
            isset($_SERVER['APP_BASE_PATH']) => $_SERVER['APP_BASE_PATH'],
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the base path is needed before the environment file and configuration load)
            is_string($basePath = Env::get('APP_BASE_PATH')) => $basePath,
            default => dirname(array_values(array_filter(
                array_keys(ClassLoader::getRegisteredLoaders()),
                fn ($path) => ! str_starts_with($path, 'phar://'),
            ))[0]),
        };
    }

    /**
     * Get the version number of the application.
     */
    public function version(): string
    {
        return static::VERSION;
    }

    /**
     * Register the basic bindings into the container.
     */
    protected function registerBaseBindings(): void
    {
        static::setInstance($this);

        $this->instance('app', $this);
        $this->instance(Container::class, $this);
        $this->instance(ContainerContract::class, $this);
        $this->instance(ApplicationContract::class, $this);
        $this->instance(\Psr\Container\ContainerInterface::class, $this);

        $this->singleton(PackageManifest::class, fn () => new PackageManifest(
            new Filesystem,
            $this->basePath(),
            $this->getCachedPackagesPath()
        ));

        // Console application must be bound before service providers because
        // resolving it triggers Kernel::getArtisan() which calls bootstrap().
        $this->singleton(
            ConsoleApplicationContract::class,
            fn ($app) => $app->make(ConsoleKernelContract::class)->getArtisan()
        );

        // StdoutLogger is resolved during Kernel bootstrap before service
        // providers run, so the binding must exist here.
        $this->singleton(
            \Hypervel\Contracts\Log\StdoutLoggerInterface::class,
            \Hypervel\Core\Logger\StdoutLogger::class
        );
    }

    /**
     * Register all of the base service providers.
     */
    protected function registerBaseServiceProviders(): void
    {
        $this->register(new EventServiceProvider($this));
        $this->register(new LogServiceProvider($this));
        $this->register(new ContextServiceProvider($this));
        $this->register(new RoutingServiceProvider($this));
    }

    /**
     * Determine if the given abstract type has been bound.
     *
     * The facade system calls has() before get() to check if a service is
     * resolvable. With auto-singleton semantics, any concrete class can be
     * resolved, so has() must return true for existing classes.
     */
    public function has(string $id): bool
    {
        return parent::has($id) || class_exists($id);
    }

    /**
     * Run the given array of bootstrap classes.
     *
     * @param string[] $bootstrappers
     */
    public function bootstrapWith(array $bootstrappers): void
    {
        $this->duringBootstrap(static function (self $app) use ($bootstrappers): void {
            $app->hasBeenBootstrapped = true;

            foreach ($bootstrappers as $bootstrapper) {
                $app->make('events')->dispatch('bootstrapping: ' . $bootstrapper, [$app]);

                $app->make($bootstrapper)->bootstrap($app);

                $app->make('events')->dispatch('bootstrapped: ' . $bootstrapper, [$app]);
            }
        });
    }

    /**
     * Wait for a concurrent startup before the HTTP kernel uses the application.
     *
     * @internal
     */
    public function awaitBootstrap(): void
    {
        if (! $this->booted || $this->bootInProgress) {
            $this->awaitIfResolving(ConsoleApplicationContract::class);
        }
    }

    /**
     * Register a callback to run before a bootstrapper.
     */
    public function beforeBootstrapping(string $bootstrapper, Closure $callback): void
    {
        $this->make('events')->listen('bootstrapping: ' . $bootstrapper, $callback);
    }

    /**
     * Register a callback to run after a bootstrapper.
     */
    public function afterBootstrapping(string $bootstrapper, Closure $callback): void
    {
        $this->make('events')->listen('bootstrapped: ' . $bootstrapper, $callback);
    }

    /**
     * Register a callback to run after loading the environment.
     */
    public function afterLoadingEnvironment(Closure $callback): void
    {
        $this->afterBootstrapping(
            Bootstrap\LoadEnvironmentVariables::class,
            $callback
        );
    }

    /**
     * Determine if the application has been bootstrapped before.
     */
    public function hasBeenBootstrapped(): bool
    {
        return $this->hasBeenBootstrapped;
    }

    /**
     * Set the base path for the application.
     *
     * Rebinds path instances on the singleton container; runtime use races
     * across coroutines and breaks every concurrent path resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setBasePath(string $basePath): static
    {
        $this->basePath = rtrim($basePath, '/');

        $this->bindPathsInContainer();

        return $this;
    }

    /**
     * Bind all of the application paths in the container.
     *
     * Rebinds path instances on the singleton container; runtime use races
     * across coroutines and breaks every concurrent path resolution.
     */
    #[BootOnly(whenShared: true)]
    protected function bindPathsInContainer(): void
    {
        $this->instance('path', $this->path());
        $this->instance('path.base', $this->basePath());
        $this->instance('path.config', $this->configPath());
        $this->instance('path.database', $this->databasePath());
        $this->instance('path.public', $this->publicPath());
        $this->instance('path.resources', $this->resourcePath());
        $this->instance('path.storage', $this->storagePath());

        $this->useBootstrapPath($this->basePath('bootstrap'));

        $this->useLangPath(value(function () {
            return is_dir($directory = $this->resourcePath('lang'))
                ? $directory
                : $this->basePath('lang');
        }));
    }

    /**
     * Get the path to the application "app" directory.
     */
    public function path(string $path = ''): string
    {
        return $this->joinPaths($this->appPath ?: $this->basePath('app'), $path);
    }

    /**
     * Set the application directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useAppPath(string $path): static
    {
        $this->appPath = $path;

        $this->instance('path', $path);

        return $this;
    }

    /**
     * Get the base path of the Hypervel installation.
     */
    public function basePath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath, $path);
    }

    /**
     * Get the path to the bootstrap directory.
     */
    public function bootstrapPath(string $path = ''): string
    {
        return $this->joinPaths($this->bootstrapPath, $path);
    }

    /**
     * Set the bootstrap file directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useBootstrapPath(string $path): static
    {
        $this->bootstrapPath = $path;

        $this->instance('path.bootstrap', $path);

        return $this;
    }

    /**
     * Get the path to the service provider list in the bootstrap directory.
     */
    public function getBootstrapProvidersPath(): string
    {
        return $this->bootstrapPath('providers.php');
    }

    /**
     * Get the path to the application configuration files.
     */
    public function configPath(string $path = ''): string
    {
        return $this->joinPaths($this->configPath ?: $this->basePath('config'), $path);
    }

    /**
     * Set the configuration directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useConfigPath(string $path): static
    {
        $this->configPath = $path;

        $this->instance('path.config', $path);

        return $this;
    }

    /**
     * Get the path to the database directory.
     */
    public function databasePath(string $path = ''): string
    {
        return $this->joinPaths($this->databasePath ?: $this->basePath('database'), $path);
    }

    /**
     * Set the database directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useDatabasePath(string $path): static
    {
        $this->databasePath = $path;

        $this->instance('path.database', $path);

        return $this;
    }

    /**
     * Get the path to the language files.
     */
    public function langPath(string $path = ''): string
    {
        return $this->joinPaths($this->langPath ?: $this->basePath('lang'), $path);
    }

    /**
     * Set the language file directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useLangPath(string $path): static
    {
        $this->langPath = $path;

        $this->instance('path.lang', $path);

        return $this;
    }

    /**
     * Get the path to the public directory.
     */
    public function publicPath(string $path = ''): string
    {
        return $this->joinPaths($this->publicPath ?: $this->basePath('public'), $path);
    }

    /**
     * Set the public / web directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function usePublicPath(string $path): static
    {
        $this->publicPath = $path;

        $this->instance('path.public', $path);

        return $this;
    }

    /**
     * Get the path to the resources directory.
     */
    public function resourcePath(string $path = ''): string
    {
        return $this->joinPaths($this->basePath('resources'), $path);
    }

    /**
     * Get the path to the views directory.
     *
     * This method returns the first configured path in the array of view paths.
     */
    public function viewPath(string $path = ''): string
    {
        $paths = $this->make('config')->array('view.paths');

        $viewPath = rtrim(
            $paths[0] ?? $this->basePath('resources/views'),
            DIRECTORY_SEPARATOR
        );

        return $this->joinPaths($viewPath, $path);
    }

    /**
     * Get the path to the storage directory.
     */
    public function storagePath(string $path = ''): string
    {
        if (isset($_ENV['HYPERVEL_STORAGE_PATH'])) {
            return $this->joinPaths($this->storagePath ?: $_ENV['HYPERVEL_STORAGE_PATH'], $path);
        }

        if (isset($_SERVER['HYPERVEL_STORAGE_PATH'])) {
            return $this->joinPaths($this->storagePath ?: $_SERVER['HYPERVEL_STORAGE_PATH'], $path);
        }

        return $this->joinPaths($this->storagePath ?: $this->basePath('storage'), $path);
    }

    /**
     * Set the storage directory.
     *
     * The configured path and its container binding are shared by every
     * request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useStoragePath(string $path): static
    {
        $this->storagePath = $path;

        $this->instance('path.storage', $path);

        return $this;
    }

    /**
     * Get the path to the environment file directory.
     */
    public function environmentPath(): ?string
    {
        return $this->environmentPath ?: $this->basePath;
    }

    /**
     * Set the directory for the environment file.
     *
     * The configured path is shared by every request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useEnvironmentPath(string $path): static
    {
        $this->environmentPath = $path;

        return $this;
    }

    /**
     * Set the environment file to be loaded during bootstrapping.
     *
     * The configured filename is shared by every request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function loadEnvironmentFrom(string $file): static
    {
        $this->environmentFile = $file;

        return $this;
    }

    /**
     * Get the environment file the application is using.
     */
    public function environmentFile(): string
    {
        return $this->environmentFile ?: '.env';
    }

    /**
     * Get the fully-qualified path to the environment file.
     */
    public function environmentFilePath(): string
    {
        return $this->environmentPath() . DIRECTORY_SEPARATOR . $this->environmentFile();
    }

    /**
     * Determine if the application configuration is cached.
     */
    public function configurationIsCached(): bool
    {
        if ($this->bound('config_loaded_from_cache')) {
            return (bool) $this->make('config_loaded_from_cache');
        }

        return $this->instance('config_loaded_from_cache', is_file($this->getCachedConfigPath()));
    }

    // Laravel's deferred-provider services.php manifest and getCachedServicesPath() are omitted.

    /**
     * Get the path to the configuration cache file.
     */
    public function getCachedConfigPath(): string
    {
        return $this->normalizeCachePath('APP_CONFIG_CACHE', 'cache/config.php');
    }

    /**
     * Get the path to the cached packages.php file.
     */
    public function getCachedPackagesPath(): string
    {
        return $this->normalizeCachePath('APP_PACKAGES_CACHE', 'cache/packages.php');
    }

    /**
     * Determine if the application routes are cached.
     */
    public function routesAreCached(): bool
    {
        if ($this->bound('routes.cached')) {
            return (bool) $this->make('routes.cached');
        }

        return $this->instance('routes.cached', is_file($this->getCachedRoutesPath()));
    }

    /**
     * Get the path to the routes cache file.
     */
    public function getCachedRoutesPath(): string
    {
        return $this->normalizeCachePath('APP_ROUTES_CACHE', 'cache/routes-v7.php');
    }

    /**
     * Determine if the application events are cached.
     */
    public function eventsAreCached(): bool
    {
        if ($this->bound('events.cached')) {
            return (bool) $this->make('events.cached');
        }

        return $this->instance('events.cached', is_file($this->getCachedEventsPath()));
    }

    /**
     * Get the path to the events cache file.
     */
    public function getCachedEventsPath(): string
    {
        return $this->normalizeCachePath('APP_EVENTS_CACHE', 'cache/events.php');
    }

    /**
     * Normalize a relative or absolute path to a cache file.
     */
    protected function normalizeCachePath(string $key, string $default): string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (cache paths are read before configuration loads, including the configuration cache's own)
        if (is_null($env = Env::get($key))) {
            return $this->bootstrapPath($default);
        }

        return Str::startsWith($env, $this->absoluteCachePathPrefixes)
            ? $env
            : $this->basePath($env);
    }

    /**
     * Add new prefix to list of absolute path prefixes.
     *
     * The prefix persists on the application singleton and affects cache-path
     * resolution for every request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function addAbsoluteCachePathPrefix(string $prefix): static
    {
        $this->absoluteCachePathPrefixes[] = $prefix;

        return $this;
    }

    /**
     * Join the given paths together.
     */
    public function joinPaths(?string $basePath, string $path = ''): string
    {
        return join_paths($basePath, $path);
    }

    /**
     * Get or check the current application environment.
     */
    public function environment(UnitEnum|array|string ...$environments): bool|string
    {
        if ($environments !== []) {
            // Hypervel: a named environments: argument is keyed by name, so read the first value, not key 0.
            $first = $environments[array_key_first($environments)];
            $patterns = is_array($first) ? $first : $environments;

            return Str::is(array_map(enum_value(...), $patterns), $this->make('env'));
        }

        return $this->make('env');
    }

    /**
     * Determine if the application is in the local environment.
     */
    public function isLocal(): bool
    {
        return $this->make('env') === 'local';
    }

    /**
     * Determine if the application is in the production environment.
     */
    public function isProduction(): bool
    {
        return $this->make('env') === 'production';
    }

    /**
     * Detect the application's current environment.
     *
     * The detected environment is shared by every request in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function detectEnvironment(Closure $callback): string
    {
        // Server commands use HTTP semantics during boot but still receive startup arguments.
        $args = $_SERVER['argv'] ?? null;

        return $this->instance('env', (new EnvironmentDetector)->detect($callback, $args));
    }

    /**
     * Determine if the application is running in the console.
     *
     * In Swoole, PHP_SAPI is always 'cli', so this defaults to true.
     * The server command sets it to false before starting the HTTP server,
     * and workers inherit that value.
     */
    public function runningInConsole(): bool
    {
        if ($this->isRunningInConsole !== null) {
            return $this->isRunningInConsole;
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the server command sets this in the process environment its workers inherit)
        return $this->isRunningInConsole = (bool) (Env::get('APP_RUNNING_IN_CONSOLE') ?? true);
    }

    /**
     * Determine if the application is running any of the given console commands.
     */
    public function runningConsoleCommand(string|array ...$commands): bool
    {
        if (! $this->runningInConsole()) {
            return false;
        }

        return in_array(
            ConsoleApplication::resolveCommandName(new ArgvInput),
            is_array($commands[0] ?? null) ? $commands[0] : $commands,
            true
        );
    }

    /**
     * Set whether the application is running in the console.
     *
     * The flag persists on the singleton Application for the worker lifetime
     * and is read by every runningInConsole() check across all coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function setRunningInConsole(bool $runningInConsole): void
    {
        $this->isRunningInConsole = $runningInConsole;
    }

    /**
     * Determine if the application is running unit tests.
     */
    public function runningUnitTests(): bool
    {
        return $this->bound('env') && $this->make('env') === 'testing';
    }

    /**
     * Determine if the application is running with debug mode enabled.
     */
    public function hasDebugModeEnabled(): bool
    {
        return $this->make('config')->boolean('app.debug');
    }

    /**
     * Get an instance of the maintenance mode manager implementation.
     */
    public function maintenanceMode(): MaintenanceModeContract
    {
        return $this->make(MaintenanceModeContract::class);
    }

    /**
     * Determine if the application is currently down for maintenance.
     */
    public function isDownForMaintenance(): bool
    {
        return $this->maintenanceMode()->active();
    }

    // Laravel's handleRequest() is omitted; the Swoole HTTP server handles requests through the kernel.

    /**
     * Handle the incoming Artisan command.
     */
    public function handleCommand(InputInterface $input): int
    {
        $kernel = $this->make(ConsoleKernelContract::class);

        $status = $kernel->handle(
            $input,
            new ConsoleOutput
        );

        $kernel->terminate($input, $status);

        return $status;
    }

    /**
     * Determine if the framework's base configuration should be merged.
     */
    public function shouldMergeFrameworkConfiguration(): bool
    {
        return $this->mergeFrameworkConfiguration;
    }

    /**
     * Indicate that the framework's base configuration should not be merged.
     *
     * The setting changes configuration bootstrap behavior for the entire
     * worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontMergeFrameworkConfiguration(): static
    {
        $this->mergeFrameworkConfiguration = false;

        return $this;
    }

    /**
     * Determine if middleware has been disabled for the application.
     */
    public function shouldSkipMiddleware(): bool
    {
        return $this->bound('middleware.disable')
            && $this->make('middleware.disable') === true;
    }

    /**
     * Register a new registered listener.
     *
     * The callback persists in the Application's registeredCallbacks array and
     * fires once per service provider registration during boot.
     */
    #[BootOnly(whenShared: true)]
    public function registered(callable $callback): void
    {
        $this->registeredCallbacks[] = $callback;
    }

    /**
     * Register all of the configured providers.
     *
     * Providers are loaded in three tiers:
     * 1. Framework providers (Hypervel\* from app.providers) — always first
     * 2. Discovered providers (from composer packages) — sorted by priority
     * 3. Application providers (non-Hypervel\* from app.providers) — always last
     *
     * The providers' bindings persist on the application for every subsequent
     * request in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function registerConfiguredProviders(): void
    {
        $providers = (new Collection($this->make('config')->array('app.providers')))
            ->partition(fn (string $provider) => str_starts_with($provider, 'Hypervel\\'));

        $discovered = static::sortByPriority($this->discoverProviders());

        $providers->splice(1, 0, [$discovered]);

        foreach ($providers->collapse()->unique() as $provider) {
            $this->register($provider);
        }

        $this->fireAppCallbacks($this->registeredCallbacks);
    }

    /**
     * Discover service providers from installed composer packages.
     *
     * @return array<int, class-string>
     */
    protected function discoverProviders(): array
    {
        return $this->make(PackageManifest::class)->providers();
    }

    /**
     * Sort providers by their priority property in descending order.
     *
     * Higher priority values are loaded first. Providers with the same
     * priority preserve their original order (stable sort).
     *
     * @param array<int, class-string> $providers
     * @return array<int, class-string>
     */
    protected static function sortByPriority(array $providers): array
    {
        if (empty($providers)) {
            return [];
        }

        // Read priority from each provider's default property value without instantiation
        $prioritized = array_map(function (string $provider) {
            $priority = 0;

            if (class_exists($provider) && is_subclass_of($provider, ServiceProvider::class)) {
                $priority = (new ReflectionClass($provider))->getDefaultProperties()['priority'] ?? 0;
            }

            return ['provider' => $provider, 'priority' => $priority];
        }, $providers);

        // Stable sort: higher priority first, original order preserved within same priority
        usort($prioritized, fn (array $a, array $b) => $b['priority'] <=> $a['priority']);

        return array_column($prioritized, 'provider');
    }

    /**
     * Register a service provider with the application.
     *
     * The provider's bindings persist on the application for every subsequent
     * request in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function register(ServiceProvider|string $provider, bool $force = false): ServiceProvider
    {
        if (($registered = $this->getProvider($provider)) && ! $force) {
            return $registered;
        }

        // If the given "provider" is a string, we will resolve it, passing in the
        // application instance automatically for the developer. This is simply
        // a more convenient way of specifying your service provider classes.
        if (is_string($provider)) {
            $provider = $this->resolveProvider($provider);
        }

        // Hypervel-specific: providers may opt out of registration via isEnabled()
        // returning false (e.g. gated on runtime config/env). A disabled provider
        // is instantiated but never registered or booted, its bindings/singletons
        // properties are skipped, and it is not tracked as a registered provider.
        if (! $provider->isEnabled()) {
            return $provider;
        }

        $provider->register();

        // If there are bindings / singletons set as properties on the provider we
        // will spin through them and register them with the application, which
        // serves as a convenience layer while registering a lot of bindings.
        if (property_exists($provider, 'bindings')) {
            foreach ($provider->bindings as $key => $value) {
                $this->bind($key, $value);
            }
        }

        if (property_exists($provider, 'singletons')) {
            foreach ($provider->singletons as $key => $value) {
                $key = is_int($key) ? $value : $key;
                $this->singleton($key, $value);
            }
        }

        $this->markAsRegistered($provider);

        // If the application has already booted, we will call this boot method on
        // the provider class so it has an opportunity to do its boot logic and
        // will be ready for any usage by this developer's application logic.
        if ($this->isBooted()) {
            $this->bootProvider($provider);
        }

        return $provider;
    }

    /**
     * Get the registered service provider instance if it exists.
     */
    public function getProvider(ServiceProvider|string $provider): ?ServiceProvider
    {
        $name = is_string($provider) ? $provider : get_class($provider);

        return $this->serviceProviders[$name] ?? null;
    }

    /**
     * Get the registered service provider instances if any exist.
     */
    public function getProviders(ServiceProvider|string $provider): array
    {
        $name = is_string($provider) ? $provider : get_class($provider);

        return Arr::where($this->serviceProviders, fn ($value) => $value instanceof $name);
    }

    /**
     * Resolve a service provider instance from the class name.
     */
    public function resolveProvider(string $provider): ServiceProvider
    {
        return new $provider($this);
    }

    /**
     * Mark the given provider as registered.
     */
    protected function markAsRegistered(ServiceProvider $provider): void
    {
        $class = get_class($provider);

        $this->serviceProviders[$class] = $provider;

        $this->loadedProviders[$class] = true;
    }

    // Laravel's deferred-provider methods are omitted; providers register once at worker startup.

    /**
     * Determine if the application has booted.
     */
    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * Boot the application's service providers.
     */
    public function boot(): void
    {
        if ($this->isBooted() && ! $this->bootInProgress) {
            return;
        }

        $this->duringBootstrap($this->bootProvidersAndCallbacks(...));
    }

    /**
     * Boot the providers and finish registrations made during boot.
     */
    private function bootProvidersAndCallbacks(): void
    {
        if ($this->isBooted() || $this->bootInProgress) {
            return;
        }

        $this->bootInProgress = true;

        // Constructing the HTTP kernel writes its middleware groups and aliases onto
        // the router, replacing existing entries, so it must happen before providers
        // boot and change them. Laravel builds the kernel before bootstrapping too.
        if ($this->bound(HttpKernelContract::class)) {
            $this->make(HttpKernelContract::class);
        }

        $this->fireAppCallbacks($this->bootingCallbacks);

        array_walk($this->serviceProviders, function ($p) {
            $this->bootProvider($p);
        });

        // Once the application has booted we will also fire some "booted" callbacks
        // for any listeners that need to do work after this initial booting gets
        // finished. This is useful when ordering the boot-up processes we run.
        $this->booted = true;

        // booted() runs callbacks added after this point immediately.
        $callbacks = $this->bootedCallbacks;
        $this->fireAppCallbacks($callbacks);
    }

    /**
     * Keep an early console provisional until the outermost bootstrap finishes.
     *
     * @param Closure(self): void $bootstrap
     * @internal
     */
    public function duringBootstrap(Closure $bootstrap): void
    {
        $this->withResolutionBarrier(ConsoleApplicationContract::class, function () use ($bootstrap): void {
            if ($this->bootFailureCallbacks !== null) {
                $bootstrap($this);
                return;
            }

            $this->afterBootCallbacks = [];
            $this->bootFailureCallbacks = [];
            try {
                $bootstrap($this);
                $callbacks = $this->afterBootCallbacks;
                $this->afterBootCallbacks = null;
                foreach ($callbacks as $callback) {
                    $callback();
                }
            } catch (Throwable $exception) {
                foreach ($this->bootFailureCallbacks as $rollback) {
                    $rollback();
                }
                throw $exception;
            } finally {
                $this->bootInProgress = false;
                $this->afterBootCallbacks = null;
                $this->bootFailureCallbacks = null;
            }
        });
    }

    /**
     * Queue one callback per owner while the application is booting.
     *
     * @internal
     */
    public function deferDuringBoot(object $owner, Closure $callback): bool
    {
        if ($this->afterBootCallbacks === null) {
            return false;
        }

        $this->afterBootCallbacks[spl_object_id($owner)] = $callback;
        return true;
    }

    /**
     * Discard provisional state if the current boot fails.
     *
     * @internal
     */
    public function onBootFailure(Closure $callback): void
    {
        if ($this->bootFailureCallbacks !== null) {
            $this->bootFailureCallbacks[] = $callback;
        }
    }

    /**
     * Track a resolution listener until its owning application is ready to attach it.
     *
     * @internal
     */
    #[BootOnly]
    public function trackAfterResolvingListener(Closure $listener): void
    {
        $this->ownedResolvingListeners[spl_object_id($listener)] = ['listener' => $listener, 'attached' => false];
    }

    /**
     * Attach an owned listener once, after the application's boot callbacks have finished.
     *
     * @internal
     */
    public function attachAfterResolvingListener(string $abstract, Closure $listener, Closure $onReady): void
    {
        $id = spl_object_id($listener);
        if (($this->ownedResolvingListeners[$id]['listener'] ?? null) !== $listener) {
            return;
        }

        $attach = function () use ($abstract, $listener, $onReady, $id): void {
            if (! $this->ownedResolvingListeners[$id]['attached']) {
                $this->afterResolving($abstract, $listener);
                $this->ownedResolvingListeners[$id]['attached'] = true;
            }
            $onReady($this);
        };

        if (! $this->deferDuringBoot($listener, $attach)) {
            $attach();
        }
    }

    /**
     * Boot the given service provider.
     */
    protected function bootProvider(ServiceProvider $provider): void
    {
        $provider->callBootingCallbacks();

        if (method_exists($provider, 'boot')) {
            $this->call([$provider, 'boot']);
        }

        $provider->callBootedCallbacks();
    }

    /**
     * Register a new boot listener.
     *
     * The callback fires once during application boot; runtime use after boot
     * stores the closure on the singleton Application with no future boot to
     * listen for.
     */
    #[BootOnly(whenShared: true)]
    public function booting(callable $callback): void
    {
        $this->bootingCallbacks[] = $callback;
    }

    /**
     * Register a new "booted" listener.
     *
     * If the app has already booted, the callback fires immediately and is
     * never invoked again, but remains stored on the singleton Application for
     * the worker lifetime.
     */
    #[BootOnly(whenShared: true)]
    public function booted(callable $callback): void
    {
        $this->bootedCallbacks[] = $callback;

        if ($this->isBooted()) {
            $callback($this);
        }
    }

    /**
     * Register a terminating callback with the application.
     *
     * Callbacks persist for the worker's lifetime and fire on every subsequent
     * request — per-request use leaks the closure and anything it captures
     * across every request the worker handles. Use defer() for per-request
     * "after the response" cleanup.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function terminating(callable|string $callback): static
    {
        $this->terminatingCallbacks[] = $callback;

        return $this;
    }

    /**
     * Terminate the application.
     */
    public function terminate(): void
    {
        $exception = null;

        foreach ($this->terminatingCallbacks as $callback) {
            try {
                $this->call($callback);
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $exception ??= $throwable;
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Call the booting callbacks for the application.
     *
     * @param callable[] $callbacks
     */
    protected function fireAppCallbacks(array &$callbacks): void
    {
        $index = 0;

        while ($index < count($callbacks)) {
            $callbacks[$index]($this);

            ++$index;
        }
    }

    /**
     * Throw an HttpException with the given data.
     *
     * @throws HttpException
     * @throws NotFoundHttpException
     */
    public function abort(int $code, string $message = '', array $headers = []): never
    {
        if ($code === 404) {
            throw new NotFoundHttpException($message, headers: $headers);
        }

        throw new HttpException($code, $message, headers: $headers);
    }

    /**
     * Get the service providers that have been loaded.
     *
     * @return array<string, bool>
     */
    public function getLoadedProviders(): array
    {
        return $this->loadedProviders;
    }

    /**
     * Determine if the given service provider is loaded.
     */
    public function providerIsLoaded(string $provider): bool
    {
        return isset($this->loadedProviders[$provider]);
    }

    /**
     * Get the current application locale.
     */
    public function getLocale(): string
    {
        return $this->make(TranslatorContract::class)->getLocale();
    }

    /**
     * Determine if the application locale is the given locale.
     */
    public function isLocale(string $locale): bool
    {
        return $this->getLocale() === $locale;
    }

    /**
     * Get the current application locale.
     */
    public function currentLocale(): string
    {
        return $this->getLocale();
    }

    /**
     * Get the current application fallback locale.
     */
    public function getFallbackLocale(): string
    {
        return $this->make(TranslatorContract::class)->getFallback();
    }

    /**
     * Set the current application locale.
     */
    public function setLocale(string $locale): void
    {
        // Config supplies the boot defaults; the Translator owns the request-local
        // current locale and worker-shared fallback thereafter.
        $translator = $this->make(TranslatorContract::class);

        $previous = $translator->getLocale();
        $translator->setLocale($locale);

        $events = $this->make(DispatcherContract::class);

        if ($events->hasListeners(LocaleUpdated::class)) {
            $events->dispatch(new LocaleUpdated($locale, $previous));
        }
    }

    /**
     * Set the current application fallback locale.
     *
     * The fallback is stored on the shared translator and affects every
     * request in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function setFallbackLocale(string $fallbackLocale): void
    {
        $this->make(TranslatorContract::class)->setFallback($fallbackLocale);
    }

    /**
     * Register the core class aliases in the container.
     *
     * Keys are canonical string binding names (matching Laravel). Values are
     * class/interface aliases that resolve to the same binding. When code calls
     * make(SomeClass::class), getAlias() maps it to the string key, which
     * finds the service provider's binding.
     *
     * IMPORTANT: When a service has a string binding (via singleton/bind in a
     * service provider), its concrete and contract classes MUST be listed here
     * as aliases. Hypervel's container auto-singletons unbound concrete classes
     * — if a class isn't aliased to its string key, make(Class::class) bypasses
     * the string binding and creates a separate cached instance, resulting in
     * two instances of the same service in the container.
     */
    protected function registerCoreContainerAliases(): void
    {
        foreach ([
            'app' => [
                \Hypervel\Foundation\Application::class,
                \Hypervel\Contracts\Foundation\Application::class,
                \Hypervel\Container\Container::class,
                \Hypervel\Contracts\Container\Container::class,
                \Psr\Container\ContainerInterface::class,
            ],
            'auth' => [
                \Hypervel\Auth\AuthManager::class,
                \Hypervel\Contracts\Auth\Factory::class,
            ],
            'auth.driver' => [\Hypervel\Contracts\Auth\Guard::class],
            'auth.password' => [
                \Hypervel\Auth\Passwords\PasswordBrokerManager::class,
                \Hypervel\Contracts\Auth\PasswordBrokerFactory::class,
            ],
            'auth.password.broker' => [
                \Hypervel\Auth\Passwords\PasswordBroker::class,
                \Hypervel\Contracts\Auth\PasswordBroker::class,
            ],
            'blade.compiler' => [\Hypervel\View\Compilers\BladeCompiler::class],
            'cache' => [
                \Hypervel\Cache\CacheManager::class,
                \Hypervel\Contracts\Cache\Factory::class,
            ],
            'cache.store' => [
                \Hypervel\Cache\Repository::class,
                \Hypervel\Contracts\Cache\Repository::class,
                \Psr\SimpleCache\CacheInterface::class,
            ],
            'composer' => [\Hypervel\Support\Composer::class],
            'config' => [
                \Hypervel\Config\Repository::class,
                \Hypervel\Contracts\Config\Repository::class,
            ],
            'cookie' => [
                \Hypervel\Cookie\CookieJar::class,
                \Hypervel\Contracts\Cookie\Factory::class,
                \Hypervel\Contracts\Cookie\QueueingFactory::class,
            ],
            'db' => [
                \Hypervel\Database\DatabaseManager::class,
                \Hypervel\Database\ConnectionResolverInterface::class,
            ],
            'db.connection' => [
                \Hypervel\Database\Connection::class,
                \Hypervel\Database\ConnectionInterface::class,
            ],
            'db.factory' => [\Hypervel\Database\Connectors\ConnectionFactory::class],
            'db.schema' => [\Hypervel\Database\Schema\SchemaProxy::class],
            'db.transactions' => [\Hypervel\Database\DatabaseTransactionsManager::class],
            'encrypter' => [
                \Hypervel\Encryption\Encrypter::class,
                \Hypervel\Contracts\Encryption\Encrypter::class,
                \Hypervel\Contracts\Encryption\StringEncrypter::class,
            ],
            'events' => [
                \Hypervel\Events\Dispatcher::class,
                \Hypervel\Contracts\Events\Dispatcher::class,
            ],
            'files' => [\Hypervel\Filesystem\Filesystem::class],
            'filesystem' => [
                \Hypervel\Filesystem\FilesystemManager::class,
                \Hypervel\Contracts\Filesystem\Factory::class,
            ],
            'filesystem.disk' => [\Hypervel\Contracts\Filesystem\Filesystem::class],
            'hash' => [\Hypervel\Hashing\HashManager::class],
            'hash.driver' => [\Hypervel\Contracts\Hashing\Hasher::class],
            'image' => [\Hypervel\Image\ImageManager::class],
            'jwt' => [
                \Hypervel\Jwt\JwtManager::class,
                \Hypervel\Jwt\Contracts\ManagerContract::class,
            ],
            'log' => [
                \Hypervel\Log\LogManager::class,
                \Psr\Log\LoggerInterface::class,
            ],
            'mail.manager' => [
                \Hypervel\Mail\MailManager::class,
                \Hypervel\Contracts\Mail\Factory::class,
            ],
            'mailer' => [
                \Hypervel\Mail\Mailer::class,
                \Hypervel\Contracts\Mail\Mailer::class,
                \Hypervel\Contracts\Mail\MailQueue::class,
            ],
            'migration.creator' => [\Hypervel\Database\Migrations\MigrationCreator::class],
            'migration.repository' => [
                \Hypervel\Database\Migrations\DatabaseMigrationRepository::class,
                \Hypervel\Database\Migrations\MigrationRepositoryInterface::class,
            ],
            'migrator' => [\Hypervel\Database\Migrations\Migrator::class],
            'queue' => [
                \Hypervel\Queue\QueueManager::class,
                \Hypervel\Contracts\Queue\Factory::class,
                \Hypervel\Contracts\Queue\Monitor::class,
            ],
            'queue.connection' => [\Hypervel\Contracts\Queue\Queue::class],
            'queue.failer' => [\Hypervel\Queue\Failed\FailedJobProviderInterface::class],
            'queue.listener' => [\Hypervel\Queue\Listener::class],
            'queue.worker' => [\Hypervel\Queue\Worker::class],
            'redirect' => [
                \Hypervel\Routing\Redirector::class,
            ],
            'redis' => [
                \Hypervel\Redis\RedisManager::class,
                \Hypervel\Contracts\Redis\Factory::class,
            ],
            'redis.connection' => [
                \Hypervel\Contracts\Redis\Connection::class,
            ],
            'request' => [
                \Hypervel\Http\Request::class,
                \Symfony\Component\HttpFoundation\Request::class,
            ],
            \Hypervel\Http\Response::class => [
                \Symfony\Component\HttpFoundation\Response::class,
            ],
            'router' => [
                \Hypervel\Routing\Router::class,
                \Hypervel\Contracts\Routing\Registrar::class,
                \Hypervel\Contracts\Routing\BindingRegistrar::class,
            ],
            'session' => [\Hypervel\Session\SessionManager::class],
            'session.store' => [
                \Hypervel\Session\Store::class,
                \Hypervel\Contracts\Session\Session::class,
            ],
            'translation.loader' => [
                \Hypervel\Translation\FileLoader::class,
                \Hypervel\Contracts\Translation\Loader::class,
            ],
            'translator' => [
                \Hypervel\Translation\Translator::class,
                \Hypervel\Contracts\Translation\Translator::class,
            ],
            'url' => [
                \Hypervel\Routing\UrlGenerator::class,
                \Hypervel\Contracts\Routing\UrlGenerator::class,
            ],
            'validation.presence' => [\Hypervel\Validation\PresenceVerifierInterface::class],
            'validator' => [
                \Hypervel\Validation\Factory::class,
                \Hypervel\Contracts\Validation\Factory::class,
            ],
            'view' => [
                \Hypervel\View\Factory::class,
                \Hypervel\Contracts\View\Factory::class,
            ],
            'view.engine.resolver' => [\Hypervel\View\Engines\EngineResolver::class],
            'view.finder' => [\Hypervel\View\ViewFinderInterface::class],
        ] as $key => $aliases) {
            foreach ($aliases as $alias) {
                $this->alias($key, $alias);
            }
        }
    }

    /**
     * Flush the container of all bindings and resolved instances.
     *
     * Clears the worker-lifetime application registry; runtime use breaks
     * every concurrent resolution in the worker.
     */
    #[TestsOnly]
    public function flush(): void
    {
        parent::flush();

        $this->loadedProviders = [];
        $this->bootInProgress = false;
        $this->afterBootCallbacks = null;
        $this->bootFailureCallbacks = null;
        $this->ownedResolvingListeners = [];
        $this->bootedCallbacks = [];
        $this->bootingCallbacks = [];
        $this->reboundCallbacks = [];
        $this->registeredCallbacks = [];
        $this->serviceProviders = [];
        $this->resolvingCallbacks = [];
        $this->terminatingCallbacks = [];
        $this->beforeResolvingCallbacks = [];
        $this->afterResolvingCallbacks = [];
        $this->afterResolvingAttributeCallbacks = [];
        $this->globalBeforeResolvingCallbacks = [];
        $this->globalResolvingCallbacks = [];
        $this->globalAfterResolvingCallbacks = [];
    }

    /**
     * Leave the source application's unfinished boot callbacks with their owner.
     */
    public function __clone(): void
    {
        parent::__clone();
        $this->bootInProgress = false;
        $this->afterBootCallbacks = null;
        $this->bootFailureCallbacks = null;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        parent::flushState();

        static::flushMacros();
    }

    /**
     * Get the application namespace.
     *
     * @throws RuntimeException
     */
    public function getNamespace(): string
    {
        if (isset($this->namespace)) {
            return $this->namespace;
        }

        $contents = @file_get_contents($this->basePath('composer.json'));

        if ($contents === false) {
            throw new RuntimeException('Unable to detect application namespace.');
        }

        try {
            $composer = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to detect application namespace.', previous: $exception);
        }

        if (! is_array($composer)) {
            throw new RuntimeException('Unable to detect application namespace.');
        }

        $mappings = data_get($composer, 'autoload.psr-4', []);
        $appPath = realpath($this->path());

        if (! is_array($mappings) || ! is_string($appPath)) {
            throw new RuntimeException('Unable to detect application namespace.');
        }

        foreach ($mappings as $namespace => $paths) {
            if (! is_string($namespace) || (! is_string($paths) && ! is_array($paths))) {
                throw new RuntimeException('Unable to detect application namespace.');
            }

            foreach ((array) $paths as $path) {
                if (! is_string($path)) {
                    throw new RuntimeException('Unable to detect application namespace.');
                }

                $candidatePath = realpath($this->basePath($path));

                if (is_string($candidatePath) && $candidatePath === $appPath) {
                    return $this->namespace = $namespace;
                }
            }
        }

        throw new RuntimeException('Unable to detect application namespace.');
    }
}
