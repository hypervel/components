<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Closure;
use Composer\Autoload\ClassLoader;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Contracts\Translation\Translator as TranslatorContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Events\EventServiceProvider;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Configuration\ApplicationBuilder;
use Hypervel\Foundation\Events\LocaleUpdated;
use Hypervel\Foundation\Support\Providers\RouteServiceProvider;
use Hypervel\Log\Context\ContextServiceProvider;
use Hypervel\Log\LogServiceProvider;
use Hypervel\Routing\RoutingServiceProvider;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Env;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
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

use function array_column;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function dirname;
use function extension_loaded;
use function filter_var;
use function Hypervel\Filesystem\join_paths;
use function Hypervel\Support\enum_value;
use function in_array;
use function ini_get;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_null;
use function is_string;
use function is_subclass_of;
use function json_decode;
use function method_exists;
use function property_exists;
use function realpath;
use function rtrim;
use function str_starts_with;
use function trim;
use function usort;

class Application extends Container implements ApplicationContract
{
    use Macroable;

    /**
     * The Hypervel framework version.
     */
    public const string VERSION = '0.4';

    private const string CONNECTION_HINT = ' Inject Hypervel\Database\ConnectionResolverInterface and call connection() when the operation runs.';

    protected const array RESOLUTION_HINTS = [
        'db.connection' => self::CONNECTION_HINT,
        Connection::class => self::CONNECTION_HINT,
        ConnectionInterface::class => self::CONNECTION_HINT,
    ];

    /**
     * The base path for the Hypervel installation.
     */
    protected ?string $basePath = null;

    private ?string $packageRoot = null;

    private bool $refreshPackages = false;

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

    /** @var array<string, list<Closure(static): void>> */
    private array $beforeBootstrappingCallbacks = [];

    /** @var array<string, list<Closure(static): void>> */
    private array $afterBootstrappingCallbacks = [];

    /**
     * Indicates if the application is running in the console.
     */
    protected ?bool $isRunningInConsole = null;

    /**
     * Indicates if the application has "booted".
     */
    protected bool $booted = false;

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
     * @var array<class-string<ServiceProvider>, ServiceProvider>
     */
    protected array $serviceProviders = [];

    /**
     * The names of the loaded service providers.
     *
     * @var array<class-string<ServiceProvider>, bool>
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

        // @phpstan-ignore identical.alwaysFalse (SWOOLE_HOOK_ALL omits the native cURL hook when Swoole is built without cURL support.)
        if ((SWOOLE_HOOK_ALL & SWOOLE_HOOK_NATIVE_CURL) === 0) {
            throw new RuntimeException('Swoole must be built with native cURL support. Rebuild it with --enable-swoole-curl.');
        }
    }

    /**
     * Configure and create a new application builder instance.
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
        return self::explicitBasePath() ?? dirname(array_values(array_filter(
            array_keys(ClassLoader::getRegisteredLoaders()),
            fn ($path) => ! str_starts_with($path, 'phar://'),
        ))[0]);
    }

    /** @internal */
    public static function explicitBasePath(): ?string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (needed before configuration loads)
        $path = $_ENV['APP_BASE_PATH'] ?? $_SERVER['APP_BASE_PATH'] ?? Env::get('APP_BASE_PATH');

        return is_string($path) && $path !== '' ? $path : null;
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

        $this->singleton(PackageManifest::class, function (): PackageManifest {
            $manifest = new PackageManifest(
                new Filesystem,
                $this->projectPath(),
                $this->getCachedPackagesPath(),
                discoverRootPackage: $this->packageRoot !== null,
            );

            // Composer updates the project without clearing a separate development runtime.
            if ($this->refreshPackages && $manifest->manifestPath === $this->basePath('bootstrap/cache/packages.php')) {
                $manifest->build();
            }

            return $manifest;
        });

        // Bound here because registering the configured providers needs it. It is
        // first resolved at that point, after the configuration has loaded.
        $this->singleton(ModuleRegistry::class, function () {
            $manifest = $this->make(PackageManifest::class);

            return new ModuleRegistry(
                $manifest->modules(),
                $manifest->vendorPath,
                $this->make('config')->array('modules.disabled')
            );
        });

        // Console application must be bound before service providers because
        // resolving it triggers Kernel::getArtisan() which calls bootstrap().
        $this->bind(
            \Hypervel\Contracts\Console\Application::class,
            fn ($app) => $app->make(\Hypervel\Contracts\Console\Kernel::class)->getArtisan()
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
     */
    public function bootstrapWith(array $bootstrappers): void
    {
        $this->hasBeenBootstrapped = true;

        foreach ($bootstrappers as $bootstrapper) {
            foreach ($this->beforeBootstrappingCallbacks[$bootstrapper] ?? [] as $callback) {
                $callback($this);
            }

            $this->make($bootstrapper)->bootstrap($this);

            foreach ($this->afterBootstrappingCallbacks[$bootstrapper] ?? [] as $callback) {
                $callback($this);
            }
        }
    }

    /**
     * Register a callback to run before a bootstrapper.
     *
     * @param Closure(static): void $callback
     */
    #[BootOnly(whenShared: true)]
    public function beforeBootstrapping(string $bootstrapper, Closure $callback): void
    {
        $this->beforeBootstrappingCallbacks[$bootstrapper][] = $callback;
    }

    /**
     * Register a callback to run after a bootstrapper.
     *
     * @param Closure(static): void $callback
     */
    #[BootOnly(whenShared: true)]
    public function afterBootstrapping(string $bootstrapper, Closure $callback): void
    {
        $this->afterBootstrappingCallbacks[$bootstrapper][] = $callback;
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
     * The Composer project root. In a package, basePath() points to the writable runtime instead.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function projectPath(string $path = ''): string
    {
        return $this->packageRoot === null ? $this->basePath($path) : $this->joinPaths($this->packageRoot, $path);
    }

    /** @internal Changing the project after discovery would discard provider exclusions. */
    #[BootOnly(whenShared: true)]
    public function usePackageRoot(string $root, bool $refreshPackages): void
    {
        if ($this->resolvedShared(PackageManifest::class)) {
            throw new RuntimeException('Resolve PackageManifest in beforeBootstrapping(RegisterProviders::class, ...) in tests/app.php so discovery uses the package root.');
        }

        $this->packageRoot = $root;
        $this->refreshPackages = $refreshPackages;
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
        return $this->environmentPath ?? $this->basePath;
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
        if (trim($path) === '') {
            throw new InvalidArgumentException('The environment directory cannot be blank.');
        }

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
        if (trim($file) === '') {
            throw new InvalidArgumentException('The environment filename cannot be blank.');
        }

        $this->environmentFile = $file;

        return $this;
    }

    /**
     * Get the environment file the application is using.
     */
    public function environmentFile(): string
    {
        return $this->environmentFile ?? '.env';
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

        // @phpstan-ignore return.type (a cache path variable holds a path)
        return Str::startsWith($env, $this->absoluteCachePathPrefixes)
            ? $env
            // @phpstan-ignore argument.type (a cache path variable holds a path)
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
            // A named environments argument has a string key.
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
        if (! $this->runningInConsole() || $commands === []) {
            return false;
        }

        $first = $commands[array_key_first($commands)];
        $list = is_array($first) ? $first : $commands;

        return in_array(
            ConsoleApplication::resolveCommandName(new ArgvInput),
            $list,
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
     * Listeners run after all configured providers have registered. Adding one later
     * retains it on the worker without running it.
     */
    #[BootOnly(whenShared: true)]
    public function registered(callable $callback): void
    {
        $this->registeredCallbacks[] = $callback;
    }

    /**
     * Register all of the configured providers.
     *
     * Providers are loaded in four tiers:
     * 1. Framework providers (Hypervel\* from app.providers) — always first
     * 2. Discovered providers (from composer packages) — sorted by priority
     * 3. Module providers — each enabled module in load order, a module's own
     *    providers sorted by priority
     * 4. Application providers (non-Hypervel\* from app.providers) — always last
     *
     * The providers' bindings persist on the application for every subsequent
     * request in the worker.
     *
     * @param null|Closure(list<class-string>): array<int, class-string> $configure
     */
    #[BootOnly(whenShared: true)]
    public function registerConfiguredProviders(?Closure $configure = null): void
    {
        $registry = $this->make(ModuleRegistry::class);

        /** @var array<array-key, class-string> $configured */
        $configured = $this->make('config')->array('app.providers');
        $framework = [];
        $application = [];
        foreach ($configured as $provider) {
            $module = $registry->forClass($provider);
            if ($module !== null && ! $registry->isEnabled($module->name)) {
                continue;
            }

            if (str_starts_with($provider, 'Hypervel\\')) {
                $framework[] = $provider;
            } else {
                $application[] = $provider;
            }
        }

        $groups = [$framework, static::sortByPriority($this->discoverProviders())];
        foreach ($registry->enabled() as $module) {
            $groups[] = static::sortByPriority($module->providers);
        }
        $groups[] = $application;

        $classes = array_merge(...$groups);
        $classes[] = RouteServiceProvider::class;
        $classes = array_unique($classes);
        if ($configure !== null) {
            $classes = $configure(array_values($classes));
        }

        foreach ($classes as $provider) {
            $this->register($provider);
        }

        $this->fireAppCallbacks($this->registeredCallbacks);
    }

    /**
     * Discover service providers from installed composer packages.
     *
     * The providers of modules are left out, whether or not the module is enabled.
     * They are registered in the modules tier.
     *
     * @return array<int, class-string>
     */
    protected function discoverProviders(): array
    {
        return array_values(array_diff(
            $this->make(PackageManifest::class)->providers(),
            ...array_column($this->make(ModuleRegistry::class)->all(), 'providers')
        ));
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
        $name = is_string($provider) ? $provider : $provider::class;

        return $this->serviceProviders[$name] ?? null;
    }

    /**
     * Get the registered service provider instances if any exist.
     */
    public function getProviders(ServiceProvider|string $provider): array
    {
        $name = is_string($provider) ? $provider : $provider::class;

        return Arr::where($this->serviceProviders, fn ($value) => $value instanceof $name);
    }

    /**
     * Resolve a service provider instance from the class name.
     */
    public function resolveProvider(string $provider): ServiceProvider
    {
        // @phpstan-ignore return.type (a provider name names a service provider class)
        return new $provider($this);
    }

    /**
     * Mark the given provider as registered.
     */
    protected function markAsRegistered(ServiceProvider $provider): void
    {
        $class = $provider::class;

        $this->serviceProviders[$class] = $provider;

        $this->loadedProviders[$class] = true;
    }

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
        if ($this->isBooted()) {
            return;
        }

        // Build the HTTP kernel before providers edit the router. Its constructor
        // replaces middleware groups and aliases.
        if ($this->bound(HttpKernelContract::class)) {
            $this->make(HttpKernelContract::class);
        }

        $this->fireAppCallbacks($this->bootingCallbacks);

        $booted = [];
        while ($pending = array_diff_key($this->serviceProviders, $booted)) {
            // Let providers added during boot register their patterns before routes load.
            if (count($pending) > 1) {
                unset($pending[RouteServiceProvider::class]);
            }

            $booted += $pending;
            foreach (array_keys($pending) as $class) {
                $this->bootProvider($this->serviceProviders[$class]);
            }
        }

        $this->booted = true;

        // Nested booted callbacks run immediately once the application is booted.
        $callbacks = $this->bootedCallbacks;
        $this->fireAppCallbacks($callbacks);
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
     * Map both the concrete class and its contracts to the provider's string key.
     * An unaliased concrete class resolves to a separate cached instance.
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
        $this->beforeBootstrappingCallbacks = [];
        $this->afterBootstrappingCallbacks = [];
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
