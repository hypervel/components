<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bootstrap;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\ClassMap\ClassMapManager;
use Hypervel\Support\Attributes\BootOrTestsOnly;

use function array_merge;
use function is_file;

final class RegisterProviders
{
    /** @var list<class-string> */
    private array $providers = [];

    private ?string $bootstrapProviderPath = null;

    /** @var null|Closure(list<class-string>): array<int, class-string> */
    private ?Closure $configure = null;

    /** @param array<int, class-string> $providers */
    #[BootOrTestsOnly]
    public function merge(array $providers, ?string $bootstrapProviderPath): void
    {
        $this->bootstrapProviderPath = $bootstrapProviderPath;

        foreach ($providers as $provider) {
            $this->providers[] = $provider;
        }
    }

    /**
     * Apply test overrides after discovery so they also cover installed packages.
     *
     * @param Closure(list<class-string>): array<int, class-string> $configure
     */
    #[BootOrTestsOnly]
    public function configureUsing(Closure $configure): void
    {
        $this->configure = $configure;
    }

    public function bootstrap(ApplicationContract $app): void
    {
        // Each application opens a registration window; GenerateProxies closes it before provider boot.
        AspectCollector::unseal();
        ClassMapManager::unseal();

        if (! $app->configurationIsCached()) {
            $providers = $this->providers;

            if ($this->bootstrapProviderPath !== null && is_file($this->bootstrapProviderPath)) {
                $providers = array_merge($providers, require $this->bootstrapProviderPath);
            }

            if ($providers !== []) {
                $config = $app->make('config');
                $config->set('app.providers', array_merge($config->array('app.providers'), $providers));
            }
        }

        $app->registerConfiguredProviders($this->configure);
    }
}
