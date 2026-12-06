<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bootstrap;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\ClassMap\ClassMapManager;
use Hypervel\Support\Attributes\BootOrTestsOnly;

use function array_filter;
use function array_merge;
use function array_unique;
use function array_values;
use function class_exists;
use function file_exists;

class RegisterProviders
{
    /**
     * The service providers that should be merged before registration.
     *
     * @var array<int, class-string>
     */
    protected static array $merge = [];

    /**
     * The path to the bootstrap provider configuration file.
     */
    protected static ?string $bootstrapProviderPath = null;

    /**
     * Bootstrap the given application.
     */
    public function bootstrap(ApplicationContract $app): void
    {
        // Each application opens a registration window; GenerateProxies closes it before provider boot.
        AspectCollector::unseal();
        ClassMapManager::unseal();

        if (! $app->bound('config_loaded_from_cache')
            || $app->make('config_loaded_from_cache') === false) {
            $this->mergeAdditionalProviders($app);
        }

        $app->registerConfiguredProviders();
    }

    /**
     * Merge the additional configured providers into the configuration.
     */
    protected function mergeAdditionalProviders(ApplicationContract $app): void
    {
        if (static::$bootstrapProviderPath
            && file_exists(static::$bootstrapProviderPath)) {
            $packageProviders = require static::$bootstrapProviderPath;

            foreach ($packageProviders as $index => $provider) {
                if (! class_exists($provider)) {
                    unset($packageProviders[$index]);
                }
            }
        }

        $app->make('config')->set(
            'app.providers',
            array_merge(
                $app->make('config')->array('app.providers'),
                static::$merge,
                array_values($packageProviders ?? []),
            ),
        );
    }

    /**
     * Merge the given providers into the provider configuration before registration.
     *
     * The provider list persists in a static property used during the
     * RegisterProviders bootstrapper; runtime use has no effect on
     * already-registered providers.
     *
     * @param array<int, class-string|string> $providers
     */
    #[BootOrTestsOnly]
    public static function merge(array $providers, ?string $bootstrapProviderPath = null): void
    {
        static::$bootstrapProviderPath = $bootstrapProviderPath;

        static::$merge = array_values(array_filter(array_unique(
            array_merge(static::$merge, $providers)
        )));
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$bootstrapProviderPath = null;

        static::$merge = [];
    }
}
