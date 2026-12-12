<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Providers\ModulesServiceProvider;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Broadcast;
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
