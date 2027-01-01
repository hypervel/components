<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use Hypervel\Tests\Testing\Fixtures\CleanupActions;
use RuntimeException;
use stdClass;

use function json_decode;
use function json_encode;

class ProviderMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'app/Providers/FooServiceProvider.php',
    ];

    protected ?string $originalProvidersContents = null;

    protected function setUp(): void
    {
        parent::setUp();

        $path = $this->app->getBootstrapProvidersPath();
        $files = new Filesystem;

        if ($files->isFile($path)) {
            $this->originalProvidersContents = $files->get($path);
        }
    }

    protected function tearDown(): void
    {
        $files = new Filesystem;
        $providersPath = $this->app->getBootstrapProvidersPath();

        if ($this->originalProvidersContents !== null) {
            $restore = fn () => $files->replace(
                $providersPath,
                $this->originalProvidersContents,
            );
        } else {
            $restore = static function () use ($files, $providersPath): void {
                if ($files->isFile($providersPath) && ! $files->delete($providersPath)) {
                    throw new RuntimeException("Unable to delete the owned generated providers file [{$providersPath}].");
                }
            };
        }

        CleanupActions::run(
            $restore,
            fn () => parent::tearDown(),
        );
    }

    public function testItCanGenerateServiceProviderFile(): void
    {
        $this->artisan('make:provider', ['name' => 'FooServiceProvider'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Providers;',
            'use Hypervel\Support\ServiceProvider;',
            'class FooServiceProvider extends ServiceProvider',
            'public function register()',
            'public function boot()',
        ], 'app/Providers/FooServiceProvider.php');

        $this->assertEquals([
            'App\Providers\FooServiceProvider',
        ], require $this->app->getBootstrapProvidersPath());
    }

    public function testMissingBootstrapFileReportsTheUnregisteredProvider(): void
    {
        unlink($this->app->getBootstrapProvidersPath());

        $this->artisan('make:provider', ['name' => 'FooServiceProvider'])
            ->assertFailed()
            ->assertOutputContains('bootstrap/providers.php');

        $this->assertFileExists($this->app->path('Providers/FooServiceProvider.php'));
    }

    public function testItRegistersModuleProviderInComposerJsonAndCallsModuleSync(): void
    {
        $module = $this->createTemporaryModule();
        $files = new Filesystem;
        $composerPath = $module->path('composer.json');

        $package = json_decode($files->get($composerPath), false, 512, JSON_THROW_ON_ERROR);
        $package->require = new stdClass;
        $files->put($composerPath, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $syncCalled = false;
        Artisan::command('module:sync', function () use (&$syncCalled): int {
            $syncCalled = true;

            return Command::SUCCESS;
        });

        $this->artisan('make:provider', [
            'name' => 'ExtraServiceProvider',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $this->assertTrue($syncCalled);
        $this->assertFileExists($module->sourcePath('Providers/ExtraServiceProvider.php'));
        $this->assertStringContainsString(
            'namespace Modules\Shop\Providers;',
            $files->get($module->sourcePath('Providers/ExtraServiceProvider.php')),
        );

        $rawComposer = $files->get($composerPath);
        $this->assertStringContainsString('"require": {}', $rawComposer);
        $updated = json_decode($rawComposer, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(
            ['Modules\Shop\Providers\ExtraServiceProvider'],
            $updated['extra']['hypervel']['providers'],
        );
    }
}
