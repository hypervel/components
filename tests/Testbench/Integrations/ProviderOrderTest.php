<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Integrations;

use Acme\ProviderOrderTest\ApplicationProvider;
use Acme\ProviderOrderTest\PackageProvider;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Providers\BlogServiceProvider;
use Hypervel\Tests\Testbench\Fixtures\Providers\ChildServiceProvider;
use Override;
use PHPUnit\Framework\Attributes\Test;

class ProviderOrderTest extends TestCase
{
    private int $exceptionHandlerBoots = 0;

    #[Override]
    protected function resolveApplication(): ApplicationContract
    {
        $app = Application::configure(static::applicationBasePath())
            ->withProviders([ApplicationProvider::class])
            ->create();
        $app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog'], disabled: ['blog']));
        $app->beforeBootstrapping(HandleExceptions::class, function (): void {
            ++$this->exceptionHandlerBoots;
        });

        return $app;
    }

    #[Override]
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [PackageProvider::class, ChildServiceProvider::class, BlogServiceProvider::class];
    }

    #[Test]
    public function itRunsApplicationExceptionHandlerHooks(): void
    {
        $this->assertSame(1, $this->exceptionHandlerBoots);
    }

    #[Test]
    public function itSkipsDisabledModulesEvenWhenListedAsPackageProviders(): void
    {
        $this->assertNull($this->app->getProvider(BlogServiceProvider::class));
    }

    #[Test]
    public function itLetsTheApplicationOverridePackageBindings(): void
    {
        $this->assertSame('application', $this->app->make('child.loaded'));
        $this->assertSame('application', $this->app->make('vendor.binding'));

        $path = $this->app->getCachedConfigPath();
        $config = $this->app->make('config')->all();
        $config['app']['providers'] = \array_values(\array_diff($config['app']['providers'], $this->getPackageProviders($this->app)));

        try {
            \file_put_contents($path, '<?php return ' . \var_export($config, true) . ';');
            $this->reloadApplication();

            $this->assertSame('application', $this->app->make('child.loaded'));
            $this->assertSame('application', $this->app->make('vendor.binding'));
        } finally {
            unlink($path);
        }
    }
}

namespace Acme\ProviderOrderTest;

use Hypervel\Support\ServiceProvider;

final class PackageProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('vendor.binding', 'package');
    }
}

final class ApplicationProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('child.loaded', 'application');
        $this->app->instance('vendor.binding', 'application');
    }
}
