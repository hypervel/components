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

class RegisterProvidersTest extends TestCase
{
    use VerifiesDoubles;

    public function testRegisterProviders(): void
    {
        $manifest = Double::for(PackageManifest::class)->strict();
        $manifest->expects('providers')
            ->returns([
                TestOneServiceProvider::class,
            ]);

        $app = new Application($this->app->basePath());
        $config = new Repository(['app' => ['providers' => [TestTwoServiceProvider::class]]]);
        $app->instance('config_loaded_from_cache', false);
        $app->instance('config', $config);
        $app->instance(PackageManifest::class, $manifest);
        $app->instance(ModuleRegistry::class, new ModuleRegistry([], $app->basePath('vendor')));

        $app->make(RegisterProviders::class)->merge([TestThreeServiceProvider::class], null);
        $app->make(RegisterProviders::class)->bootstrap($app);

        $this->assertSame([TestTwoServiceProvider::class, TestThreeServiceProvider::class], $config->array('app.providers'));
        $this->assertSame('foo', $app->make('foo'));
        $this->assertSame('bar', $app->make('bar'));
        $this->assertSame('baz', $app->make('baz'));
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
