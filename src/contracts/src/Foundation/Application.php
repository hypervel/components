<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Foundation;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UnitEnum;

interface Application extends CachesConfiguration, CachesRoutes, Container
{
    /**
     * Get the version number of the application.
     */
    public function version(): string;

    /**
     * Run the given array of bootstrap classes.
     *
     * @param array<array-key, string> $bootstrappers
     */
    public function bootstrapWith(array $bootstrappers): void;

    /** @param Closure(static): void $callback */
    #[BootOnly(whenShared: true)]
    public function beforeBootstrapping(string $bootstrapper, Closure $callback): void;

    /** @param Closure(static): void $callback */
    #[BootOnly(whenShared: true)]
    public function afterBootstrapping(string $bootstrapper, Closure $callback): void;

    /**
     * Determine if the application has been bootstrapped before.
     */
    public function hasBeenBootstrapped(): bool;

    /**
     * Set the base path for the application.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setBasePath(string $basePath): static;

    /**
     * Get the base path of the Hypervel installation.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function basePath(string $path = ''): string;

    /**
     * The Composer root, equal to basePath() except in package development.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function projectPath(string $path = ''): string;

    /**
     * Get the path to the bootstrap directory.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function bootstrapPath(string $path = ''): string;

    /**
     * Set the bootstrap file directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useBootstrapPath(string $path): static;

    /**
     * Get the path to the service provider list in the bootstrap directory.
     */
    public function getBootstrapProvidersPath(): string;

    /**
     * Get the path to the application "app" directory.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function path(string $path = ''): string;

    /**
     * Set the application directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useAppPath(string $path): static;

    /**
     * Get the path to the application configuration files.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function configPath(string $path = ''): string;

    /**
     * Set the configuration directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useConfigPath(string $path): static;

    /**
     * Get the path to the database directory.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function databasePath(string $path = ''): string;

    /**
     * Set the database directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useDatabasePath(string $path): static;

    /**
     * Get the path to the language files.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function langPath(string $path = ''): string;

    /**
     * Set the language file directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useLangPath(string $path): static;

    /**
     * Get the path to the public directory.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function publicPath(string $path = ''): string;

    /**
     * Set the public / web directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function usePublicPath(string $path): static;

    /**
     * Get the path to the resources directory.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function resourcePath(string $path = ''): string;

    /**
     * Get the path to the views directory.
     *
     * This method returns the first configured path in the array of view paths.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function viewPath(string $path = ''): string;

    /**
     * Get the path to the storage directory.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function storagePath(string $path = ''): string;

    /**
     * Set the storage directory.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useStoragePath(string $path): static;

    /**
     * Join the given paths together.
     *
     * @return ($path is non-empty-string ? non-empty-string : string)
     */
    public function joinPaths(?string $basePath, string $path = ''): string;

    /**
     * Get or check the current application environment.
     *
     * @param array<array-key, string|UnitEnum>|string|UnitEnum ...$environments
     */
    public function environment(UnitEnum|array|string ...$environments): bool|string;

    /**
     * Determine if the application is in the local environment.
     */
    public function isLocal(): bool;

    /**
     * Determine if the application is in the production environment.
     */
    public function isProduction(): bool;

    /**
     * Detect the application's current environment.
     */
    #[BootOnly(whenShared: true)]
    public function detectEnvironment(Closure $callback): string;

    /**
     * Set the callback to resolve the application's environment.
     *
     * @param null|(callable(array<int, string>|string): (bool|string)) $callback
     */
    #[BootOnly(whenShared: true)]
    public function resolveEnvironmentUsing(?callable $callback): void;

    /**
     * Get the path to the environment file directory.
     */
    public function environmentPath(): ?string;

    /**
     * Set the directory for the environment file.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useEnvironmentPath(string $path): static;

    /**
     * Set the environment file to be loaded during bootstrapping.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function loadEnvironmentFrom(string $file): static;

    /**
     * Get the environment file the application is using.
     */
    public function environmentFile(): string;

    /**
     * Get the fully-qualified path to the environment file.
     */
    public function environmentFilePath(): string;

    /**
     * Determine if the application is running in the console.
     *
     * In Swoole, PHP_SAPI is always 'cli', so the value is determined by
     * explicit framework signals rather than SAPI detection.
     */
    public function runningInConsole(): bool;

    /**
     * Determine if the application is running any of the given console commands.
     *
     * @param array<array-key, string>|string ...$commands
     */
    public function runningConsoleCommand(string|array ...$commands): bool;

    /**
     * Determine if the application is running unit tests.
     */
    public function runningUnitTests(): bool;

    /**
     * Determine if the application is running with debug mode enabled.
     */
    public function hasDebugModeEnabled(): bool;

    /**
     * Get an instance of the maintenance mode manager implementation.
     */
    public function maintenanceMode(): MaintenanceMode;

    /**
     * Determine if the application is currently down for maintenance.
     */
    public function isDownForMaintenance(): bool;

    /**
     * Register a new registered listener.
     */
    #[BootOnly(whenShared: true)]
    public function registered(callable $callback): void;

    /**
     * Register all of the configured providers.
     *
     * @param null|Closure(list<class-string>): array<int, class-string> $configure
     */
    #[BootOnly(whenShared: true)]
    public function registerConfiguredProviders(?Closure $configure = null): void;

    /**
     * Register a service provider with the application.
     *
     * @template TProvider of ServiceProvider
     *
     * @param class-string<TProvider>|ServiceProvider|string $provider
     * @return ($provider is class-string<TProvider> ? TProvider : ServiceProvider)
     */
    #[BootOnly(whenShared: true)]
    public function register(ServiceProvider|string $provider, bool $force = false): ServiceProvider;

    /**
     * Get the registered service provider instance if it exists.
     *
     * @template TProvider of ServiceProvider
     *
     * @param class-string<TProvider>|ServiceProvider|string $provider
     * @return ($provider is class-string<TProvider> ? null|TProvider : null|ServiceProvider)
     */
    public function getProvider(ServiceProvider|string $provider): ?ServiceProvider;

    /**
     * Get the registered providers matching a class or interface.
     *
     * @template TProvider of object
     *
     * @param class-string<TProvider>|ServiceProvider|string $provider
     * @return ($provider is class-string<TProvider> ? array<class-string<ServiceProvider&TProvider>, ServiceProvider&TProvider> : array<class-string<ServiceProvider>, ServiceProvider>)
     */
    public function getProviders(ServiceProvider|string $provider): array;

    /**
     * Resolve a service provider instance from the class name.
     *
     * @template TProvider of ServiceProvider
     *
     * @param class-string<TProvider>|string $provider
     * @return ($provider is class-string<TProvider> ? TProvider : ServiceProvider)
     */
    public function resolveProvider(string $provider): ServiceProvider;

    /**
     * Determine if the application has booted.
     */
    public function isBooted(): bool;

    /**
     * Boot the application's service providers.
     */
    public function boot(): void;

    /**
     * Register a new boot listener.
     */
    #[BootOnly(whenShared: true)]
    public function booting(callable $callback): void;

    /**
     * Register a new "booted" listener.
     */
    #[BootOnly(whenShared: true)]
    public function booted(callable $callback): void;

    /**
     * Throw an HttpException with the given data.
     *
     * @param array<string, mixed> $headers
     *
     * @throws HttpException
     * @throws NotFoundHttpException
     */
    public function abort(int $code, string $message = '', array $headers = []): never;

    /**
     * Get the service providers that have been loaded.
     *
     * @return array<class-string<ServiceProvider>, bool>
     */
    public function getLoadedProviders(): array;

    /**
     * Determine if the given service provider is loaded.
     */
    public function providerIsLoaded(string $provider): bool;

    /**
     * Get the current application locale.
     */
    public function getLocale(): string;

    /**
     * Determine if the application locale is the given locale.
     */
    public function isLocale(string $locale): bool;

    /**
     * Get the current application locale.
     */
    public function currentLocale(): string;

    /**
     * Get the current application fallback locale.
     */
    public function getFallbackLocale(): string;

    /**
     * Set the current application locale.
     */
    public function setLocale(string $locale): void;

    /**
     * Set the current application fallback locale.
     */
    #[BootOnly(whenShared: true)]
    public function setFallbackLocale(string $fallbackLocale): void;

    /**
     * Determine if the application events are cached.
     */
    public function eventsAreCached(): bool;

    /**
     * Get the path to the events cache file.
     */
    public function getCachedEventsPath(): string;

    /**
     * Get the path to the cached packages.php file.
     */
    public function getCachedPackagesPath(): string;

    /**
     * Determine if the framework's base configuration should be merged.
     */
    public function shouldMergeFrameworkConfiguration(): bool;

    /**
     * Indicate that the framework's base configuration should not be merged.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontMergeFrameworkConfiguration(): static;

    /**
     * Determine if middleware has been disabled for the application.
     */
    public function shouldSkipMiddleware(): bool;

    /**
     * Register a terminating callback with the application.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function terminating(callable|string $callback): static;

    /**
     * Terminate the application.
     */
    public function terminate(): void;

    /**
     * Get the application namespace.
     *
     * @throws RuntimeException
     */
    public function getNamespace(): string;
}
