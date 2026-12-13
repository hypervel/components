<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules;

use Composer\Autoload\ClassLoader;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Console\Kernel;
use Hypervel\Foundation\Providers\ModulesServiceProvider;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Modules\Concerns\UsesFixtureModules;
use LogicException;

use function array_filter;
use function dirname;
use function str_ends_with;
use function ucfirst;

class ModulesServiceProviderTest extends TestCase
{
    use UsesFixtureModules;

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [ModulesServiceProviderTestConfigReader::class];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('view.paths', [
            ...$app->make('config')->array('view.paths'),
            dirname(__DIR__) . '/Fixtures/module-view-overrides',
        ]);
    }

    #[WithConfig('blog.title', 'Our blog')]
    public function testModuleConfigIsMergedUnderTheApplicationConfig(): void
    {
        $this->assertSame('Our blog', config('blog.title'));
        $this->assertSame(15, config('blog.per_page'));
        $this->assertSame('pdf', config('reports.format'));
    }

    public function testModuleConfigIsAvailableWhileLaterProvidersRegister(): void
    {
        $this->assertSame('Blog', $this->app->make('blog.title.while.registering'));
    }

    public function testModuleConfigIsNotMergedWhenTheConfigurationIsCached(): void
    {
        $this->app->make('config')->set('blog', null);
        $this->app->instance('config_loaded_from_cache', true);

        (new ModulesServiceProvider($this->app))->register();

        $this->assertNull(config('blog'));
    }

    public function testTwoModulesWithTheSameConfigFileNameThrow(): void
    {
        $this->app->instance(ModuleRegistry::class, $this->registryWithSharedConfigFileName());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The modules [alpha] and [bravo] both have a [config/shared.php] file.');

        (new ModulesServiceProvider($this->app))->register();
    }

    public function testDisabledModuleLeavesItsConfigFileNameFree(): void
    {
        $this->app->instance(ModuleRegistry::class, $this->registryWithSharedConfigFileName(['alpha']));

        (new ModulesServiceProvider($this->app))->register();

        $this->assertSame('bravo', config('shared.owner'));
    }

    public function testViewsAndComponentsRender(): void
    {
        $html = view('blog::posts.index')->render();

        $this->assertStringContainsString('<h1>Welcome to the blog</h1>', $html);
        $this->assertStringContainsString('<div class="blog-alert">Anonymous</div>', $html);
        $this->assertStringContainsString('<span class="blog-badge">Class</span>', $html);
    }

    public function testApplicationCanOverrideModuleViews(): void
    {
        $this->assertStringContainsString('Overridden by the application', view('reports::summary')->render());
    }

    public function testTranslationsAreLoaded(): void
    {
        $this->assertSame('Welcome to the blog', __('blog::messages.welcome'));
        $this->assertSame('Read the whole post', __('Read more'));
    }

    public function testMigrationPathsAreRegistered(): void
    {
        $this->assertEqualsCanonicalizing([
            ModuleFixtures::path('blog', 'database/migrations'),
            ModuleFixtures::path('billing', 'database/migrations'),
            ModuleFixtures::path('reports', 'database/migrations'),
        ], $this->app->make('migrator')->paths());
    }

    public function testCommandsAndConsoleRoutesAreRegistered(): void
    {
        $this->artisan('blog:publish')->expectsOutput('Posts published')->assertSuccessful();
        $this->artisan('blog:hello')->expectsOutput('Hello from the blog module')->assertSuccessful();

        $this->assertCount(1, array_filter(
            $this->app->make(Schedule::class)->events(),
            fn ($event): bool => str_ends_with((string) $event->command, 'blog:hello')
        ));
    }

    public function testApplicationCommandsOverrideModuleCommandsOfTheSameName(): void
    {
        $files = new Filesystem;
        $directory = ParallelTesting::tempDir('ModulesCommandOverride');
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($directory));

        $appCommandDirectory = $this->app->path('Console/Commands/ModuleOverrideTest');
        $files->ensureDirectoryExists($appCommandDirectory);

        $files->put("{$appCommandDirectory}/OverridePublishCommand.php", <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Console\Commands\ModuleOverrideTest;

use Hypervel\Console\Command;

class OverridePublishCommand extends Command
{
    protected ?string $signature = 'blog:publish';

    public function handle(): int
    {
        $this->line('App override published');

        return self::SUCCESS;
    }
}
PHP);

        $appConsoleRoutes = "{$directory}/console.php";
        $files->put($appConsoleRoutes, <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Artisan;

Artisan::command('blog:hello', function (): void {
    $this->line('Hello from the application');
});
PHP);

        $loader = new ClassLoader;
        $loader->addPsr4('App\Console\Commands\ModuleOverrideTest\\', "{$appCommandDirectory}/");
        $loader->register();

        $previousKernel = $this->app->make(ConsoleKernelContract::class);

        try {
            $kernel = new Kernel($this->app, $this->app->make('events'));
            $this->app->instance(ConsoleKernelContract::class, $kernel);
            Artisan::clearResolvedInstance(ConsoleKernelContract::class);

            $kernel->addCommandPaths([$appCommandDirectory])
                ->addCommandRoutePaths([$appConsoleRoutes]);

            $this->assertSame(0, $kernel->call('blog:publish'));
            $this->assertSame("App override published\n", $kernel->output());

            $this->assertSame(0, $kernel->call('blog:hello'));
            $this->assertSame("Hello from the application\n", $kernel->output());
        } finally {
            $this->app->instance(ConsoleKernelContract::class, $previousKernel);
            Artisan::clearResolvedInstance(ConsoleKernelContract::class);
            $loader->unregister();
            $files->deleteDirectory($appCommandDirectory);
        }
    }

    public function testModuleCommandsAreDiscoveredWithoutAnApplicationNamespace(): void
    {
        $files = new Filesystem;
        $basePath = ParallelTesting::tempDir('ModulesWithoutAppNamespace');
        $files->deleteDirectory($basePath);
        $files->ensureDirectoryExists("{$basePath}/bootstrap/cache");
        $files->put("{$basePath}/composer.json", '{}');
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($basePath));

        $app = new Application($basePath);
        $app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));

        $kernel = new Kernel($app, $app->make('events'));
        $app->instance(ConsoleKernelContract::class, $kernel);

        try {
            $kernel->bootstrap();

            $this->assertTrue($kernel->getArtisan()->has('blog:publish'));
            $this->assertTrue($kernel->getArtisan()->has('blog:hello'));
        } finally {
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
        }
    }

    public function testModuleConsoleDiscoveryIsSkippedWhenBootProvidersDoesNotRun(): void
    {
        $app = new Application(static::applicationBasePath());
        $app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));

        $kernel = new Kernel($app, $app->make('events'));
        $app->instance(ConsoleKernelContract::class, $kernel);

        try {
            $kernel->bootstrapWithoutBootingProviders();
            $kernel->bootstrap();

            $this->assertFalse($kernel->getArtisan()->has('blog:publish'));
            $this->assertFalse($kernel->getArtisan()->has('blog:hello'));
        } finally {
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
        }
    }

    public function testModuleConsoleDiscoveryDoesNotRunBeforeProvidersFinishBooting(): void
    {
        $app = new Application(static::applicationBasePath());
        $app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));

        $kernel = new Kernel($app, $app->make('events'));
        $app->instance(ConsoleKernelContract::class, $kernel);

        $bootingRan = false;
        $hasCommand = null;
        $hasRouteCommand = null;

        $app->booting(static function () use ($kernel, &$bootingRan, &$hasCommand, &$hasRouteCommand): void {
            $bootingRan = true;
            $artisan = $kernel->getArtisan();
            $hasCommand = $artisan->has('blog:publish');
            $hasRouteCommand = $artisan->has('blog:hello');
        });

        try {
            $kernel->bootstrap();

            $this->assertTrue($bootingRan);
            $this->assertFalse($hasCommand);
            $this->assertFalse($hasRouteCommand);
        } finally {
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
        }
    }

    public function testChannelsAreRegistered(): void
    {
        $this->assertTrue(Broadcast::getChannels()->has('blog.posts.{id}'));
    }

    #[WithConfig('modules.disabled', ['reports'])]
    public function testNothingIsWiredForADisabledModule(): void
    {
        $this->assertFalse($this->app->bound('reports.registered'));
        $this->assertNull(config('reports'));
        $this->assertFalse(view()->exists('reports::summary'));
        $this->assertSame('reports::messages.summary', __('reports::messages.summary'));
        $this->assertNotContains(ModuleFixtures::path('reports', 'database/migrations'), $this->app->make('migrator')->paths());
        $this->assertArrayNotHasKey('reports:generate', Artisan::all());

        // The other modules are still wired.
        $this->assertSame('Blog', config('blog.title'));
        $this->assertArrayHasKey('blog:publish', Artisan::all());
    }

    /**
     * Build a registry of two modules that each ship config/shared.php.
     *
     * @param array<int, string> $disabled
     */
    private function registryWithSharedConfigFileName(array $disabled = []): ModuleRegistry
    {
        $files = new Filesystem;
        $basePath = ParallelTesting::tempDir('ModulesServiceProviderTest');

        $files->deleteDirectory($basePath);
        $this->beforeApplicationDestroyed(fn () => $files->deleteDirectory($basePath));

        $manifest = [];

        foreach (['alpha', 'bravo'] as $name) {
            $files->ensureDirectoryExists("{$basePath}/modules/{$name}/config");
            $files->put("{$basePath}/modules/{$name}/config/shared.php", "<?php return ['owner' => '{$name}'];");

            $manifest["modules/{$name}"] = [
                'version' => '1.0.0',
                'module' => [
                    'name' => $name,
                    'install_path' => "../../modules/{$name}",
                    'namespaces' => ['Modules\\' . ucfirst($name) . '\\' => ['src/']],
                    'requires' => [],
                    'dev_requires' => [],
                    'local' => true,
                    'checksum' => '',
                ],
            ];
        }

        $files->ensureDirectoryExists("{$basePath}/vendor/composer");

        return new ModuleRegistry($manifest, "{$basePath}/vendor", $disabled);
    }
}

class ModulesServiceProviderTestConfigReader extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('blog.title.while.registering', $this->app->make('config')->get('blog.title'));
    }
}
