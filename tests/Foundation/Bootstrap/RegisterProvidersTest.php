<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Bootstrap;

use Hypervel\Config\Repository;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

class RegisterProvidersTest extends TestCase
{
    use VerifiesDoubles;

    public function testRegisterProviders(): void
    {
        $mergedProviders = null;
        $config = Double::for(Repository::class)->strict();
        $config->expects('array')
            ->times(2)
            ->with('app.providers')
            ->resolves(function () use (&$mergedProviders) {
                return $mergedProviders ?? [TestTwoServiceProvider::class];
            });
        $config->expects('set')
            ->with('app.providers', Argument::type('array'))
            ->resolves(function (string $key, array $value) use (&$mergedProviders) {
                $mergedProviders = $value;
            });
        $manifest = Double::for(PackageManifest::class)->strict();
        $manifest->expects('providers')
            ->returns([
                TestOneServiceProvider::class,
            ]);

        $app = new Application($this->app->basePath());
        $app->singleton('config', fn () => $config);
        $app->singleton(PackageManifest::class, fn () => $manifest);
        $app->instance(ModuleRegistry::class, new ModuleRegistry([], $app->basePath('vendor')));

        (new RegisterProviders)->bootstrap($app);

        // TestOneServiceProvider discovered via PackageManifest, registers 'foo'
        $this->assertSame('foo', $app->make('foo'));

        // TestTwoServiceProvider from config app.providers, registers 'bar'
        $this->assertSame('bar', $app->make('bar'));
    }
}

class TestOneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('foo', function () {
            return 'foo';
        });
    }
}

class TestTwoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('bar', function () {
            return 'bar';
        });
    }
}

class TestThreeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('baz', function () {
            return 'baz';
        });
    }
}

class TestFourServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('qux', function () {
            return 'qux';
        });
    }
}
