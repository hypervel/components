<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use PHPUnit\Framework\Attributes\TestWith;

use function json_decode;
use function json_encode;

class ModuleMakeCommandTest extends TestCase
{
    protected Filesystem $files;

    protected ?string $originalComposer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $composerPath = $this->app->basePath('composer.json');

        if ($this->files->isFile($composerPath)) {
            $this->originalComposer = $this->files->get($composerPath);
        }
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->app->basePath('modules'));
        $this->files->deleteDirectory($this->app->basePath('stubs'));

        $composerPath = $this->app->basePath('composer.json');

        if ($this->originalComposer !== null) {
            $this->files->replace($composerPath, $this->originalComposer);
        } else {
            $this->files->delete($composerPath);
        }

        parent::tearDown();
    }

    #[TestWith(['OrderManagement', 'order-management', 'OrderManagement'])]
    #[TestWith(['order-management', 'order-management', 'OrderManagement'])]
    #[TestWith(['order_management', 'order-management', 'OrderManagement'])]
    public function testNormalizesNameCreatesFileTreeWithCustomConfigAndCallsSync(
        string $inputName,
        string $expectedSlug,
        string $expectedStudly,
    ): void {
        config()->set('modules.vendor', 'acme');
        config()->set('modules.namespace', 'Acme');

        $syncCalled = false;
        Artisan::command('module:sync', function () use (&$syncCalled): int {
            $syncCalled = true;

            return Command::SUCCESS;
        });

        $this->artisan('make:module', ['name' => $inputName])
            ->assertExitCode(0);

        $this->assertTrue($syncCalled);

        $root = $this->app->basePath("modules/{$expectedSlug}");
        $composer = json_decode($this->files->get("{$root}/composer.json"), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame("acme/{$expectedSlug}", $composer['name']);
        $this->assertSame('hypervel-module', $composer['type']);
        $this->assertSame('1.0.0', $composer['version']);
        $this->assertSame([
            "Acme\\{$expectedStudly}\\" => 'src/',
            "Acme\\{$expectedStudly}\\Database\\Factories\\" => 'database/factories/',
            "Acme\\{$expectedStudly}\\Database\\Seeders\\" => 'database/seeders/',
            "Acme\\{$expectedStudly}\\Tests\\" => 'tests/',
        ], $composer['autoload']['psr-4']);
        $this->assertSame(
            ["Acme\\{$expectedStudly}\\Providers\\{$expectedStudly}ServiceProvider"],
            $composer['extra']['hypervel']['providers'],
        );

        $providerPath = "{$root}/src/Providers/{$expectedStudly}ServiceProvider.php";
        $this->assertFileExists($providerPath);
        $this->assertStringContainsString("namespace Acme\\{$expectedStudly}\\Providers;", $this->files->get($providerPath));
        $this->assertStringContainsString("class {$expectedStudly}ServiceProvider extends ServiceProvider", $this->files->get($providerPath));

        $routesPath = "{$root}/routes/web.php";
        $this->assertFileExists($routesPath);
        $this->assertStringContainsString("{$expectedStudly} Web Routes", $this->files->get($routesPath));

        $seederPath = "{$root}/database/seeders/DatabaseSeeder.php";
        $this->assertFileExists($seederPath);
        $this->assertStringContainsString("namespace Acme\\{$expectedStudly}\\Database\\Seeders;", $this->files->get($seederPath));

        foreach (['src/Models', 'database/factories', 'database/migrations', 'tests/Feature', 'tests/Unit'] as $directory) {
            $this->assertFileExists("{$root}/{$directory}/.gitkeep");
        }
    }

    #[TestWith(['123blog'])]
    #[TestWith(['blog/admin'])]
    #[TestWith(['blog.v2'])]
    #[TestWith(['blog!'])]
    #[TestWith(['-blog'])]
    #[TestWith(['blog--shop'])]
    public function testRejectsInvalidModuleNames(string $name): void
    {
        $this->artisan('make:module', ['name' => $name])
            ->expectsOutputToContain('must be a valid package and namespace segment')
            ->assertExitCode(1);
    }

    public function testUsesCustomStubsFromApplicationStubsDirectory(): void
    {
        $this->files->ensureDirectoryExists($this->app->basePath('stubs'));
        $this->files->put(
            $this->app->basePath('stubs/module.routes.stub'),
            "<?php\n// custom routes for {{ name }}\n",
        );

        Artisan::command('module:sync', fn (): int => Command::SUCCESS);

        $this->artisan('make:module', ['name' => 'Billing'])
            ->assertExitCode(0);

        $this->assertSame(
            "<?php\n// custom routes for billing\n",
            $this->files->get($this->app->basePath('modules/billing/routes/web.php')),
        );
    }

    public function testFailsWhenModuleAlreadyExistsInRegistryOrOnDisk(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));

        $this->artisan('make:module', ['name' => 'Blog'])
            ->expectsOutputToContain('Module [blog] already exists.')
            ->assertExitCode(1);

        $this->files->ensureDirectoryExists($this->app->basePath('modules/shop'));

        $this->artisan('make:module', ['name' => 'Shop'])
            ->expectsOutputToContain('Module directory [modules/shop] already exists.')
            ->assertExitCode(1);
    }

    public function testFailsWhenWildcardDontDiscoverIsConfigured(): void
    {
        $this->files->put(
            $this->app->basePath('composer.json'),
            json_encode([
                'name' => 'test/app',
                'extra' => ['hypervel' => ['dont-discover' => ['*']]],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $this->artisan('make:module', ['name' => 'Shop'])
            ->expectsOutputToContain('package discovery')
            ->assertExitCode(1);

        $this->assertDirectoryDoesNotExist($this->app->basePath('modules/shop'));
    }
}
