<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Hypervel\Console\Application as Artisan;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\View\Factory as ViewFactoryContract;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\ClassMap\ClassMapManager;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Configuration\ConfigMutationTracker;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\View\Compilers\CompilerInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_replace_recursive;
use function array_unique;
use function clearstatcache;
use function file_exists;
use function func_get_args;
use function function_exists;
use function get_class;
use function is_array;
use function is_dir;
use function is_null;
use function is_string;
use function opcache_invalidate;
use function realpath;

abstract class ServiceProvider
{
    /**
     * The registration priority for this provider.
     *
     * Higher values are registered first among discovered package providers,
     * and among the providers of one module. Modules that do not require each
     * other load in the order of their highest provider priority. Framework
     * providers always load first and application providers last, regardless
     * of priority. Use gaps between values (10, 20, 30) to allow future
     * insertion without renumbering.
     */
    public int $priority = 0;

    /**
     * All of the registered booting callbacks.
     *
     * @var list<Closure>
     */
    protected array $bootingCallbacks = [];

    /**
     * All of the registered booted callbacks.
     *
     * @var list<Closure>
     */
    protected array $bootedCallbacks = [];

    /**
     * The paths that should be published.
     *
     * @var array<string, array<string, string>>
     */
    public static array $publishes = [];

    /**
     * The paths that should be published by group.
     *
     * @var array<string, array<string, string>>
     */
    public static array $publishGroups = [];

    /**
     * The migration paths available for publishing.
     *
     * @var array<int, string>
     */
    protected static array $publishableMigrationPaths = [];

    /**
     * Commands that should be run during the "optimize" command.
     *
     * @var array<string, string>
     */
    public static array $optimizeCommands = [];

    /**
     * Commands that should be run during the "optimize:clear" command.
     *
     * @var array<string, string>
     */
    public static array $optimizeClearCommands = [];

    /**
     * Commands that should be run during the "reload" command.
     *
     * @var array<string, string>
     */
    public static array $reloadCommands = [];

    /**
     * Create a new service provider instance.
     */
    public function __construct(
        protected ApplicationContract $app
    ) {
    }

    /**
     * Determine whether this provider should be registered and booted.
     *
     * Hypervel-specific extension (not in Laravel). Override on a subclass to
     * gate registration on runtime config / env / feature flags. When this
     * returns false the provider is instantiated but neither register() nor
     * boot() is called, its bindings/singletons properties are not processed,
     * and it is not tracked in the application's provider list.
     *
     * A module's provider is no different: returning false skips that provider
     * only, and the module stays enabled. To turn a whole module off, list it
     * in the "modules.disabled" configuration option.
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
    }

    /**
     * Register a booting callback to be run before the "boot" method is called.
     */
    public function booting(Closure $callback): void
    {
        $this->bootingCallbacks[] = $callback;
    }

    /**
     * Register a booted callback to be run after the "boot" method is called.
     */
    public function booted(Closure $callback): void
    {
        $this->bootedCallbacks[] = $callback;
    }

    /**
     * Call the registered booting callbacks.
     */
    public function callBootingCallbacks(): void
    {
        foreach ($this->bootingCallbacks as $callback) {
            $callback($this->app);
        }
    }

    /**
     * Call the registered booted callbacks.
     */
    public function callBootedCallbacks(): void
    {
        foreach ($this->bootedCallbacks as $callback) {
            $callback($this->app);
        }
    }

    /**
     * Merge the given configuration with the existing configuration.
     *
     * Top-level keys use shallow merge (app values override package defaults).
     * Keys declared in mergeableOptions() get an additional one-level-deeper
     * merge so the app can add entries to collection arrays (stores, connections,
     * guards, etc.) without losing the package's default entries.
     *
     * Called later, the merge changes configuration every request in the worker shares.
     */
    #[BootOnly]
    protected function mergeConfigFrom(string $path, string $key): void
    {
        $mergeableOptions = $this->mergeableOptions($key);

        $this->configureUsing(static function (Repository $config) use ($path, $key, $mergeableOptions): void {
            $packageDefaults = require $path;
            $appConfig = $config->array($key, []);
            $merged = array_merge($packageDefaults, $appConfig);

            foreach ($mergeableOptions as $option) {
                if (isset($packageDefaults[$option], $appConfig[$option])) {
                    $merged[$option] = array_merge(
                        $packageDefaults[$option],
                        $appConfig[$option],
                    );
                }
            }

            $config->set($key, $merged);
        });
    }

    /**
     * Get configuration arrays whose entries should be merged by name.
     *
     * Override this in a package service provider to list nested configuration
     * arrays whose entries are named. Application entries replace package entries
     * with the same name, while package entries not defined by the application
     * remain. Nested arrays not listed here are replaced completely.
     *
     * @return array<int, string>
     */
    protected function mergeableOptions(string $name): array
    {
        return [];
    }

    /**
     * Replace the given configuration with the existing configuration recursively.
     *
     * Called later, the change reaches configuration every request in the worker shares.
     */
    #[BootOnly]
    protected function replaceConfigRecursivelyFrom(string $path, string $key): void
    {
        $this->configureUsing(static function (Repository $config) use ($path, $key): void {
            $config->set($key, array_replace_recursive(
                require $path,
                $config->array($key, []),
            ));
        });
    }

    /**
     * Configure values during boot unless the cached configuration already includes them.
     *
     * @param Closure(Repository): void $callback
     */
    #[BootOnly]
    protected function configureUsing(Closure $callback): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');

        if ($this->app->bound(ConfigMutationTracker::class)) {
            $this->app->make(ConfigMutationTracker::class)->withoutRecording($config, $callback);
        } else {
            $callback($config);
        }
    }

    /**
     * Load the given routes file if routes are not already cached.
     */
    protected function loadRoutesFrom(string $path): void
    {
        if (! $this->app->routesAreCached()) {
            require $path;
        }
    }

    /**
     * Register a view file namespace.
     *
     * @param array<array-key, string>|string $path
     */
    protected function loadViewsFrom(array|string $path, string $namespace): void
    {
        $this->callAfterResolving(ViewFactoryContract::class, function ($view) use ($path, $namespace) {
            $config = $this->app->make('config');

            foreach ($config->array('view.paths') as $viewPath) {
                if (is_dir($appPath = $viewPath . '/vendor/' . $namespace)) {
                    $view->addNamespace($namespace, $appPath);
                }
            }

            $view->addNamespace($namespace, $path);
        });
    }

    /**
     * Register the given view components with a custom prefix.
     *
     * @param array<array-key, string> $components
     */
    protected function loadViewComponentsAs(string $prefix, array $components): void
    {
        $this->callAfterResolving(CompilerInterface::class, function ($blade) use ($prefix, $components) {
            foreach ($components as $alias => $component) {
                if (is_string($alias)) {
                    $blade->component($alias, $component, $prefix);
                } else {
                    $blade->component($component, null, $prefix);
                }
            }
        });
    }

    /**
     * Register a translation file namespace.
     */
    protected function loadTranslationsFrom(string $path, ?string $namespace = null): void
    {
        $this->callAfterResolving('translator', fn ($translator) => is_null($namespace)
            ? $translator->addPath($path)
            : $translator->addNamespace($namespace, $path));
    }

    /**
     * Register a JSON translation file path.
     */
    protected function loadJsonTranslationsFrom(string $path): void
    {
        $this->callAfterResolving('translator', function ($translator) use ($path) {
            $translator->addJsonPath($path);
        });
    }

    /**
     * Register database migration paths.
     *
     * @param array<array-key, string>|string $paths
     */
    protected function loadMigrationsFrom(array|string $paths): void
    {
        $this->callAfterResolving(Migrator::class, function ($migrator) use ($paths) {
            foreach ((array) $paths as $path) {
                $migrator->path($path);
            }
        });
    }

    // REMOVED: Laravel's deprecated loadFactoriesFrom() method is intentionally omitted.

    /**
     * Setup an after resolving listener, or fire immediately if already resolved.
     */
    protected function callAfterResolving(string $name, Closure $callback): void
    {
        $this->app->afterResolving($name, $callback);

        if ($this->app->resolved($name)) {
            $callback($this->app->make($name), $this->app);
        }
    }

    /**
     * Register migration paths to be published by the publish command.
     *
     * @param array<string, string> $paths
     */
    protected function publishesMigrations(array $paths, mixed $groups = null): void
    {
        $this->publishes($paths, $groups);

        if ($this->app->make('config')->boolean('database.migrations.update_date_on_publish', false)) {
            static::$publishableMigrationPaths = array_unique(
                array_merge(
                    static::$publishableMigrationPaths,
                    array_keys($paths)
                )
            );
        }
    }

    /**
     * Register paths to be published by the publish command.
     *
     * @param array<string, string> $paths
     */
    protected function publishes(array $paths, mixed $groups = null): void
    {
        $this->ensurePublishArrayInitialized($class = static::class);

        static::$publishes[$class] = array_merge(static::$publishes[$class], $paths);

        foreach ((array) $groups as $group) {
            $this->addPublishGroup($group, $paths);
        }
    }

    /**
     * Ensure the publish array for the service provider is initialized.
     */
    protected function ensurePublishArrayInitialized(string $class): void
    {
        if (! array_key_exists($class, static::$publishes)) {
            static::$publishes[$class] = [];
        }
    }

    /**
     * Add a publish group / tag to the service provider.
     *
     * @param array<string, string> $paths
     */
    protected function addPublishGroup(string $group, array $paths): void
    {
        if (! array_key_exists($group, static::$publishGroups)) {
            static::$publishGroups[$group] = [];
        }

        static::$publishGroups[$group] = array_merge(
            static::$publishGroups[$group],
            $paths
        );
    }

    /**
     * Get the paths to publish.
     *
     * @return array<string, string>
     */
    public static function pathsToPublish(?string $provider = null, ?string $group = null): array
    {
        if (! is_null($paths = static::pathsForProviderOrGroup($provider, $group))) {
            return $paths;
        }

        return (new Collection(static::$publishes))->reduce(function ($paths, $p) {
            return array_merge($paths, $p);
        }, []);
    }

    /**
     * Get the paths for the provider or group (or both).
     *
     * Returns null when no filter is specified, allowing caller to fall back to all paths.
     * Returns empty array when a filter is specified but not found.
     *
     * @return null|array<string, string>
     */
    protected static function pathsForProviderOrGroup(?string $provider, ?string $group): ?array
    {
        if ($provider && $group) {
            return static::pathsForProviderAndGroup($provider, $group);
        }
        if ($group && array_key_exists($group, static::$publishGroups)) {
            return static::$publishGroups[$group];
        }
        if ($provider && array_key_exists($provider, static::$publishes)) {
            return static::$publishes[$provider];
        }

        // Return [] if a filter was specified but not found
        // Return null if no filter was specified (allows fallback to all paths)
        return ($provider || $group) ? [] : null;
    }

    /**
     * Get the paths for the provider and group.
     *
     * @return array<string, string>
     */
    protected static function pathsForProviderAndGroup(string $provider, string $group): array
    {
        if (! empty(static::$publishes[$provider]) && ! empty(static::$publishGroups[$group])) {
            return array_intersect_key(static::$publishes[$provider], static::$publishGroups[$group]);
        }

        return [];
    }

    /**
     * Get the service providers available for publishing.
     *
     * @return list<string>
     */
    public static function publishableProviders(): array
    {
        return array_keys(static::$publishes);
    }

    /**
     * Get the migration paths available for publishing.
     *
     * @return array<int, string>
     */
    public static function publishableMigrationPaths(): array
    {
        return static::$publishableMigrationPaths;
    }

    /**
     * Get the groups available for publishing.
     *
     * @return list<string>
     */
    public static function publishableGroups(): array
    {
        return array_keys(static::$publishGroups);
    }

    /**
     * Add a provider to the bootstrap provider configuration file.
     */
    public static function addProviderToBootstrapFile(string $provider, ?string $path = null): bool
    {
        $path ??= app()->getBootstrapProvidersPath();

        if (! file_exists($path)) {
            return false;
        }

        $path = realpath($path) ?: $path;

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }

        $providers = (new Collection(require $path))
            ->merge([$provider])
            ->unique()
            ->sort()
            ->values()
            ->map(fn ($p) => '    ' . $p . '::class,')
            ->implode(PHP_EOL);

        $content = '<?php

return [
' . $providers . '
];';

        static::replaceBootstrapProviderFile($path, $content . PHP_EOL);

        return true;
    }

    /**
     * Remove a provider from the bootstrap provider file.
     *
     * @param array<int, string>|string $providersToRemove
     */
    public static function removeProviderFromBootstrapFile(string|array $providersToRemove, ?string $path = null, bool $strict = false): bool
    {
        $path ??= app()->getBootstrapProvidersPath();

        if (! file_exists($path)) {
            return false;
        }

        $path = realpath($path) ?: $path;

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }

        $providersToRemove = Arr::wrap($providersToRemove);

        $providers = (new Collection(require $path))
            ->unique()
            ->sort()
            ->values()
            ->when(
                $strict,
                static fn (Collection $providerCollection): Collection => $providerCollection->diff($providersToRemove),
                static fn (Collection $providerCollection): Collection => $providerCollection->reject(fn (string $p): bool => Str::contains($p, $providersToRemove))
            )
            ->map(fn (string $p): string => '    ' . $p . '::class,')
            ->implode(PHP_EOL);

        $content = '<?php

return [
' . $providers . '
];';

        static::replaceBootstrapProviderFile($path, $content . PHP_EOL);

        return true;
    }

    /**
     * Register commands that should run on "optimize".
     */
    protected function optimizes(?string $optimize = null, ?string $clear = null, ?string $key = null): void
    {
        $key = $this->getProviderKey($key);

        if ($optimize) {
            static::$optimizeCommands[$key] = $optimize;
        }

        if ($clear) {
            static::$optimizeClearCommands[$key] = $clear;
        }
    }

    /**
     * Register commands that should run on "reload".
     */
    protected function reloads(string $reload, ?string $key = null): void
    {
        $key = $this->getProviderKey($key);

        static::$reloadCommands[$key] = $reload;
    }

    /**
     * Get a short descriptive key for the current service provider.
     */
    protected function getProviderKey(?string $key = null): string
    {
        $key ??= (new Stringable(get_class($this)))
            ->classBasename()
            ->before('ServiceProvider')
            ->kebab()
            ->lower()
            ->trim()
            ->value();

        if (empty($key)) {
            $key = class_basename(get_class($this));
        }

        return $key;
    }

    /**
     * Register the package's custom Artisan commands.
     *
     * The commands are added to every later console application the worker creates.
     *
     * @param array<array-key, string|SymfonyCommand> $commands
     */
    #[BootOnly]
    public function commands(array $commands): void
    {
        Artisan::starting(function ($artisan) use ($commands) {
            $artisan->resolveCommands($commands);
        });
    }

    /**
     * Register AOP aspects.
     *
     * Reads `$classes` and `$priority` from each aspect class's default
     * property values via reflection (without instantiating the aspect).
     * Must be called during register(), before boot().
     *
     * @param array<int, string>|string $aspects
     */
    #[BootOnly]
    protected function aspects(string|array $aspects): void
    {
        $aspects = is_array($aspects) ? $aspects : func_get_args();

        foreach ($aspects as $aspect) {
            AspectCollector::register($aspect);
        }
    }

    /**
     * Register class map overrides.
     *
     * Applies entries to the Composer autoloader immediately.
     * Rejects loaded targets from a different source; repeating the same override is safe.
     * Must be called during register(), before the target class is autoloaded.
     *
     * @param array<class-string, string> $map originalClass => replacementFilePath
     */
    #[BootOnly]
    protected function classMap(array $map): void
    {
        ClassMapManager::add($map);
    }

    /**
     * Replace the bootstrap provider file without exposing partial contents.
     */
    protected static function replaceBootstrapProviderFile(string $path, string $content): void
    {
        clearstatcache(true, $path);

        $mode = @fileperms($path);

        if ($mode === false) {
            throw new RuntimeException("Unable to read permissions for bootstrap provider file [{$path}].");
        }

        (new Filesystem)->replace($path, $content, $mode & 0777);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }

    // REMOVED: Laravel's deferred-provider metadata APIs do not fit Hypervel's worker bootstrap model.

    /**
     * Get the default providers for a Hypervel application.
     */
    public static function defaultProviders(): DefaultProviders
    {
        return new DefaultProviders;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$publishes = [];
        static::$publishGroups = [];
        static::$publishableMigrationPaths = [];
        static::$optimizeCommands = [];
        static::$optimizeClearCommands = [];
        static::$reloadCommands = [];
    }
}
