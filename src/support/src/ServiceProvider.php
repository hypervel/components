<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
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

use function array_merge;
use function array_replace_recursive;
use function clearstatcache;
use function file_exists;
use function func_get_args;
use function function_exists;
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

    /** @var list<string|SymfonyCommand> */
    private array $providedCommands = [];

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
     * Create a new service provider instance.
     */
    public function __construct(
        protected ApplicationContract $app
    ) {
    }

    /**
     * Determine whether this provider should be registered and booted.
     *
     * Returning false leaves the provider instantiated but unregistered. The application
     * skips its bindings, register() and boot(), and leaves it out of the provider list.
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
     * @param array<string, string> $paths
     * @param null|list<string>|string $groups
     */
    protected function publishesMigrations(array $paths, array|string|null $groups = null): void
    {
        $this->app->make(ProviderRegistrations::class)->publish(
            static::class,
            $paths,
            $groups,
            updateMigrationDates: $this->app->make('config')->boolean('database.migrations.update_date_on_publish', false),
        );
    }

    /**
     * @param array<string, string> $paths
     * @param null|list<string>|string $groups
     */
    protected function publishes(array $paths, array|string|null $groups = null): void
    {
        $this->app->make(ProviderRegistrations::class)->publish(static::class, $paths, $groups);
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
        $this->app->make(ProviderRegistrations::class)->optimize($this->getProviderKey($key), $optimize, $clear);
    }

    /**
     * Register commands that should run on "reload".
     */
    protected function reloads(string $reload, ?string $key = null): void
    {
        $this->app->make(ProviderRegistrations::class)->reload($this->getProviderKey($key), $reload);
    }

    /**
     * Get a short descriptive key for the current service provider.
     */
    protected function getProviderKey(?string $key = null): string
    {
        $key ??= (new Stringable($this::class))
            ->classBasename()
            ->before('ServiceProvider')
            ->kebab()
            ->lower()
            ->trim()
            ->value();

        if (empty($key)) {
            $key = class_basename($this::class);
        }

        return $key;
    }

    /**
     * Register the package's custom Artisan commands.
     *
     * Already constructed consoles do not see commands registered later.
     *
     * @param array<array-key, string|SymfonyCommand> $commands
     */
    #[BootOnly]
    public function commands(array $commands): void
    {
        foreach ($commands as $command) {
            $this->providedCommands[] = $command;
        }
    }

    /**
     * @internal
     * @return list<string|SymfonyCommand>
     */
    final public function providedCommands(): array
    {
        return $this->providedCommands;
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

    /**
     * Get the default providers for a Hypervel application.
     */
    public static function defaultProviders(): DefaultProviders
    {
        return new DefaultProviders;
    }
}
