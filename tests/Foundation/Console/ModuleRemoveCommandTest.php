<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Composer;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

use function is_dir;
use function json_encode;

class ModuleRemoveCommandTest extends TestCase
{
    use CreatesTemporaryModules;
    use VerifiesDoubles;

    public function testRefusesUnknownModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'missing', '--force' => true])
            ->expectsOutputToContain('Module [missing] is not installed.')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testRefusesVendorInstalledModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog'], vendor: ['blog']));
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'blog', '--force' => true])
            ->expectsOutputToContain('composer remove')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testRefusesModuleRequiredByAnotherModuleInRequireOrRequireDev(): void
    {
        // billing requires blog in require
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'billing']));
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'blog', '--force' => true])
            ->expectsOutputToContain('billing')
            ->assertExitCode(1);

        // Create a registry where reports lists shop in require-dev
        $files = new Filesystem;
        $basePath = ParallelTesting::tempDir('ModuleRemoveDevDep');
        $files->deleteDirectory($basePath);
        $files->ensureDirectoryExists("{$basePath}/vendor/composer");
        $files->ensureDirectoryExists("{$basePath}/modules/shop");
        $files->ensureDirectoryExists("{$basePath}/modules/consumer");
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($basePath));

        $shop = [
            'name' => 'modules/shop',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Shop\\' => 'src/']],
            'install-path' => '../../modules/shop',
            'dist' => ['type' => 'path'],
        ];
        $consumer = [
            'name' => 'modules/consumer',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'require-dev' => ['modules/shop' => '*'],
            'autoload' => ['psr-4' => ['Modules\Consumer\\' => 'src/']],
            'install-path' => '../../modules/consumer',
            'dist' => ['type' => 'path'],
        ];
        $files->put("{$basePath}/modules/shop/composer.json", json_encode($shop, JSON_THROW_ON_ERROR));
        $files->put("{$basePath}/modules/consumer/composer.json", json_encode($consumer, JSON_THROW_ON_ERROR));

        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([
            'modules/shop' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($shop)],
            'modules/consumer' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($consumer)],
        ], "{$basePath}/vendor"));

        $this->artisan('module:remove', ['name' => 'shop', '--force' => true])
            ->expectsOutputToContain('consumer')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testConfirmationCancelsWhenDeclined(): void
    {
        $module = $this->createTemporaryModule();
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => $module->name])
            ->expectsConfirmation(
                "Remove module [{$module->name}]? This will delete [{$module->path()}] and leave its database tables untouched.",
                'no',
            )
            ->expectsOutputToContain('Command cancelled.')
            ->assertExitCode(1);

        $this->assertDirectoryExists($module->path());
        $composer->unused();
    }

    public function testRunsComposerBeforeDeletingDirectoryAndHidesComposerOutputOnSuccess(): void
    {
        $module = $this->createTemporaryModule();
        $directoryExistedDuringComposer = false;

        $composer = Double::for(Composer::class)->strict();
        $composer->expects('removePackages')
            ->with([$module->package], false, Argument::type(Closure::class))
            ->resolves(function (array $packages, bool $dev, Closure $output) use ($module, &$directoryExistedDuringComposer): bool {
                $directoryExistedDuringComposer = is_dir($module->path());
                $output('out', "Hidden composer warning during package:discover\n");

                return true;
            });
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => $module->name, '--force' => true])
            ->doesntExpectOutputToContain('Hidden composer warning during package:discover')
            ->expectsOutputToContain("Module [{$module->name}] removed successfully.")
            ->assertExitCode(0);

        $this->assertTrue($directoryExistedDuringComposer);
        $this->assertDirectoryDoesNotExist($module->path());
    }

    public function testKeepsDirectoryAndPrintsComposerOutputWhenComposerFails(): void
    {
        $module = $this->createTemporaryModule();

        $composer = Double::for(Composer::class)->strict();
        $composer->expects('removePackages')
            ->with([$module->package], false, Argument::type(Closure::class))
            ->resolves(function (array $packages, bool $dev, Closure $output): bool {
                $output('err', "Composer remove failure detail\n");

                return false;
            });
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => $module->name, '--force' => true])
            ->expectsOutputToContain('Composer remove failure detail')
            ->expectsOutputToContain("Failed to remove [{$module->package}] with Composer.")
            ->assertExitCode(1);

        $this->assertDirectoryExists($module->path());
    }
}
