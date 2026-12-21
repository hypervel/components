<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules\ModuleProviderRegistrationTest;

use Hypervel\Support\ServiceProvider;

abstract class RecordingProvider extends ServiceProvider
{
    public function register(): void
    {
        ModuleProviderRegistrationTest::$registered[] = static::class;
    }

    public function boot(): void
    {
        ModuleProviderRegistrationTest::$booted[] = static::class;
    }
}

class FrameworkProvider extends RecordingProvider
{
}

namespace App\Providers\ModuleProviderRegistrationTest;

use Hypervel\Tests\Foundation\Modules\ModuleProviderRegistrationTest\RecordingProvider;

class AppProvider extends RecordingProvider
{
}

namespace Acme\ModuleProviderRegistrationTest;

use Hypervel\Tests\Foundation\Modules\ModuleProviderRegistrationTest\RecordingProvider;

class PackageProvider extends RecordingProvider
{
}

namespace Modules\Alpha\ModuleProviderRegistrationTest;

use Hypervel\Tests\Foundation\Modules\ModuleProviderRegistrationTest\RecordingProvider;

class AlphaProvider extends RecordingProvider
{
}

class AlphaHighPriorityProvider extends RecordingProvider
{
    public int $priority = 10;
}

class AlphaDisabledProvider extends RecordingProvider
{
    public function isEnabled(): bool
    {
        return false;
    }
}

namespace Modules\Bravo\ModuleProviderRegistrationTest;

use Hypervel\Tests\Foundation\Modules\ModuleProviderRegistrationTest\RecordingProvider;

class BravoProvider extends RecordingProvider
{
}

namespace Hypervel\Tests\Foundation\Modules\ModuleProviderRegistrationTest;

use Acme\ModuleProviderRegistrationTest\PackageProvider;
use App\Providers\ModuleProviderRegistrationTest\AppProvider;
use Hypervel\Config\Repository;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Modules\Alpha\ModuleProviderRegistrationTest\AlphaDisabledProvider;
use Modules\Alpha\ModuleProviderRegistrationTest\AlphaHighPriorityProvider;
use Modules\Alpha\ModuleProviderRegistrationTest\AlphaProvider;
use Modules\Bravo\ModuleProviderRegistrationTest\BravoProvider;

class ModuleProviderRegistrationTest extends TestCase
{
    /**
     * The providers that registered, in order.
     *
     * @var list<class-string>
     */
    public static array $registered = [];

    /**
     * The providers that booted, in order.
     *
     * @var list<class-string>
     */
    public static array $booted = [];

    private Filesystem $filesystem;

    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();

        static::$registered = [];
        static::$booted = [];

        $this->filesystem = new Filesystem;
        $this->basePath = ParallelTesting::tempDir('ModuleProviderRegistrationTest');

        $this->filesystem->deleteDirectory($this->basePath);
        $this->filesystem->ensureDirectoryExists($this->basePath . '/vendor/composer');
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->basePath);

        parent::tearDown();
    }

    public function testModuleProvidersRegisterBetweenPackageAndApplicationProviders(): void
    {
        // In the packages tier its priority would put the module provider first.
        $this->registerProviders(
            providers: [FrameworkProvider::class, AppProvider::class],
            packages: [
                $this->module('alpha', providers: [AlphaHighPriorityProvider::class]),
                $this->module('bravo'),
                $this->package('acme/package', [PackageProvider::class]),
            ],
        );

        $this->assertSame([
            FrameworkProvider::class,
            PackageProvider::class,
            AlphaHighPriorityProvider::class,
            AppProvider::class,
        ], static::$registered);
    }

    public function testModulesRegisterAndBootAfterTheModulesTheyRequire(): void
    {
        $app = $this->registerProviders(packages: [
            $this->module('alpha', providers: [AlphaProvider::class], requires: ['modules/bravo']),
            $this->module('bravo', providers: [BravoProvider::class]),
        ]);

        $app->boot();

        $this->assertSame([BravoProvider::class, AlphaProvider::class], static::$registered);
        $this->assertSame([BravoProvider::class, AlphaProvider::class], static::$booted);
    }

    public function testModuleProvidersRegisterByPriority(): void
    {
        $this->registerProviders(packages: [
            $this->module('alpha', providers: [AlphaProvider::class, AlphaHighPriorityProvider::class]),
        ]);

        $this->assertSame([AlphaHighPriorityProvider::class, AlphaProvider::class], static::$registered);
    }

    public function testDisabledModuleRegistersNoProviders(): void
    {
        $this->registerProviders(
            packages: [
                $this->module('alpha', providers: [AlphaProvider::class]),
                $this->module('bravo', providers: [BravoProvider::class]),
            ],
            disabled: ['alpha'],
        );

        $this->assertSame([BravoProvider::class], static::$registered);
    }

    public function testProviderThatIsNotEnabledIsSkippedWhileItsModuleStaysEnabled(): void
    {
        $app = $this->registerProviders(packages: [
            $this->module('alpha', providers: [AlphaDisabledProvider::class, AlphaProvider::class]),
        ]);

        $this->assertSame([AlphaProvider::class], static::$registered);
        $this->assertTrue($app->make(ModuleRegistry::class)->isEnabled('alpha'));
    }

    public function testModuleProviderAlsoListedByTheApplicationRegistersOnceInTheModulesTier(): void
    {
        $this->registerProviders(
            providers: [AppProvider::class, AlphaProvider::class],
            packages: [$this->module('alpha', providers: [AlphaProvider::class])],
        );

        $this->assertSame([AlphaProvider::class, AppProvider::class], static::$registered);
    }

    public function testDisabledModuleProviderAlsoListedByTheApplicationDoesNotRegister(): void
    {
        $this->registerProviders(
            providers: [AppProvider::class, AlphaProvider::class],
            packages: [
                $this->module('alpha', providers: [AlphaProvider::class]),
                $this->module('bravo', providers: [BravoProvider::class]),
            ],
            disabled: ['alpha'],
        );

        $this->assertSame([BravoProvider::class, AppProvider::class], static::$registered);
    }

    /**
     * Register the configured providers of an application with the given installed packages.
     *
     * @param list<class-string> $providers
     * @param list<array<string, mixed>> $packages
     * @param list<string> $disabled
     */
    private function registerProviders(array $providers = [], array $packages = [], array $disabled = []): Application
    {
        $this->filesystem->put(
            $this->basePath . '/vendor/composer/installed.json',
            \json_encode(['packages' => $packages], JSON_THROW_ON_ERROR)
        );

        $app = new Application($this->basePath);

        $app->instance('config', new Repository([
            'app' => ['providers' => $providers],
            'modules' => ['disabled' => $disabled],
        ]));

        $app->instance(PackageManifest::class, new PackageManifest(
            $this->filesystem,
            $this->basePath,
            $this->basePath . '/packages.php'
        ));

        $app->registerConfiguredProviders();

        return $app;
    }

    /**
     * Create a module directory and get its installed package record.
     *
     * @param list<class-string> $providers
     * @param list<string> $requires
     * @return array<string, mixed>
     */
    private function module(string $name, array $providers = [], array $requires = []): array
    {
        $this->filesystem->ensureDirectoryExists("{$this->basePath}/modules/{$name}");

        return [
            ...$this->package("modules/{$name}", $providers),
            'type' => 'hypervel-module',
            'install-path' => "../../modules/{$name}",
            'require' => \array_fill_keys($requires, '*'),
            'autoload' => ['psr-4' => ['Modules\\' . \ucfirst($name) . '\\' => 'src/']],
        ];
    }

    /**
     * Get an installed package record.
     *
     * @param list<class-string> $providers
     * @return array<string, mixed>
     */
    private function package(string $name, array $providers): array
    {
        return [
            'name' => $name,
            'version' => '1.0.0',
            'extra' => ['hypervel' => ['providers' => $providers]],
        ];
    }
}
