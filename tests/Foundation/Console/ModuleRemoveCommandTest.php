<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Composer;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

use function is_dir;
use function json_encode;
use function symlink;

class ModuleRemoveCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testRefusesUnknownModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'missing', '--force' => true])
            ->assertOutputContains('Module [missing] is not installed.')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testRefusesVendorInstalledModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog'], vendor: ['blog']));
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'blog', '--force' => true])
            ->assertOutputContains('composer remove')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testRefusesToDeleteTheProjectWhenTheRootPackageIsAModule(): void
    {
        $module = PackageManifest::moduleMetadata([
            'name' => 'modules/shop',
            'autoload' => ['psr-4' => ['Modules\Shop\\' => 'src/']],
            'install-path' => $this->app->projectPath(),
            'dist' => ['type' => 'path'],
        ]);
        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([
            'modules/shop' => ['module' => $module],
        ], $this->app->projectPath('vendor')));
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'shop', '--force' => true])
            ->assertOutputContains('is the root package')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testRefusesModuleOutsideApplicationIncludingSymlinkedModule(): void
    {
        $files = new Filesystem;
        $externalDirectory = ParallelTesting::tempDir('ModuleRemoveExternal');
        $files->deleteDirectory($externalDirectory);
        $files->ensureDirectoryExists("{$externalDirectory}/src");
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($externalDirectory));

        $linkPath = $this->app->basePath('modules/linked');
        $files->ensureDirectoryExists($this->app->basePath('modules'));
        $files->deleteDirectory($linkPath);
        symlink($externalDirectory, $linkPath);
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($linkPath));

        $package = [
            'name' => 'modules/linked',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Linked\\' => 'src/']],
            'install-path' => $linkPath,
            'dist' => ['type' => 'path'],
        ];
        $files->put("{$externalDirectory}/composer.json", json_encode($package, JSON_THROW_ON_ERROR));

        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([
            'modules/linked' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($package)],
        ], $this->app->basePath('vendor')));

        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => 'linked', '--force' => true])
            ->assertOutputContains('is outside the application')
            ->assertOutputContains('composer remove modules/linked')
            ->assertExitCode(1);

        $this->assertDirectoryExists($externalDirectory);
        $composer->unused();
    }

    public function testRefusesModuleRequiredByAnotherModuleInRequireOrRequireDev(): void
    {
        $files = new Filesystem;
        $basePath = $this->app->basePath();
        $shopDir = "{$basePath}/modules/remove-dep-shop";
        $billingDir = "{$basePath}/modules/remove-dep-billing";
        $consumerDir = "{$basePath}/modules/remove-dep-consumer";
        $files->deleteDirectory($shopDir);
        $files->deleteDirectory($billingDir);
        $files->deleteDirectory($consumerDir);
        $files->ensureDirectoryExists($shopDir);
        $files->ensureDirectoryExists($billingDir);
        $files->ensureDirectoryExists($consumerDir);
        $this->beforeApplicationDestroyed(static function () use ($files, $shopDir, $billingDir, $consumerDir): void {
            $files->deleteDirectory($shopDir);
            $files->deleteDirectory($billingDir);
            $files->deleteDirectory($consumerDir);
        });

        $shop = [
            'name' => 'modules/remove-dep-shop',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\RemoveDepShop\\' => 'src/']],
            'install-path' => $shopDir,
            'dist' => ['type' => 'path'],
        ];
        $billing = [
            'name' => 'modules/remove-dep-billing',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'require' => ['modules/remove-dep-shop' => '*'],
            'autoload' => ['psr-4' => ['Modules\RemoveDepBilling\\' => 'src/']],
            'install-path' => $billingDir,
            'dist' => ['type' => 'path'],
        ];
        $consumer = [
            'name' => 'modules/remove-dep-consumer',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'require-dev' => ['modules/remove-dep-shop' => '*'],
            'autoload' => ['psr-4' => ['Modules\RemoveDepConsumer\\' => 'src/']],
            'install-path' => $consumerDir,
            'dist' => ['type' => 'path'],
        ];

        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        // Required via require
        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([
            'modules/remove-dep-shop' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($shop)],
            'modules/remove-dep-billing' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($billing)],
        ], "{$basePath}/vendor"));

        $this->artisan('module:remove', ['name' => 'remove-dep-shop', '--force' => true])
            ->assertOutputContains('remove-dep-billing')
            ->assertExitCode(1);

        // Required via require-dev
        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([
            'modules/remove-dep-shop' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($shop)],
            'modules/remove-dep-consumer' => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($consumer)],
        ], "{$basePath}/vendor"));

        $this->artisan('module:remove', ['name' => 'remove-dep-shop', '--force' => true])
            ->assertOutputContains('remove-dep-consumer')
            ->assertExitCode(1);

        $composer->unused();
    }

    public function testConfirmationCancelsWhenDeclined(): void
    {
        $module = $this->createLocalModule();
        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $input = (new ConsoleInput)->confirm("Remove module [{$module->name}]? This will delete [{$module->path()}] and leave its database tables untouched.", false);

        $this->artisan('module:remove', ['name' => $module->name], input: $input)
            ->assertOutputContains('Command cancelled.')
            ->assertExitCode(1);

        $this->assertDirectoryExists($module->path());
        $composer->unused();
    }

    public function testRunsComposerBeforeDeletingDirectoryAndHidesComposerOutputOnSuccess(): void
    {
        $module = $this->createLocalModule();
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
            ->assertOutputMissing('Hidden composer warning during package:discover')
            ->assertOutputContains("Module [{$module->name}] removed successfully.")
            ->assertExitCode(0);

        $this->assertTrue($directoryExistedDuringComposer);
        $this->assertDirectoryDoesNotExist($module->path());
    }

    public function testKeepsDirectoryAndPrintsComposerOutputWhenComposerFails(): void
    {
        $module = $this->createLocalModule();

        $composer = Double::for(Composer::class)->strict();
        $composer->expects('removePackages')
            ->with([$module->package], false, Argument::type(Closure::class))
            ->resolves(function (array $packages, bool $dev, Closure $output): bool {
                $output('err', "Composer remove failure detail\n");

                return false;
            });
        $this->app->instance('composer', $composer);

        $this->artisan('module:remove', ['name' => $module->name, '--force' => true])
            ->assertOutputContains('Composer remove failure detail')
            ->assertOutputContains("Failed to remove [{$module->package}] with Composer.")
            ->assertExitCode(1);

        $this->assertDirectoryExists($module->path());
    }

    public function testReturnsFailureWhenDeletingDirectoryFails(): void
    {
        $module = $this->createLocalModule();

        $composer = Double::for(Composer::class)->strict();
        $composer->expects('removePackages')
            ->with([$module->package], false, Argument::type(Closure::class))
            ->returns(true);
        $this->app->instance('composer', $composer);

        $files = Double::for(Filesystem::class)->strict();
        $files->expects('deleteDirectory')->with($module->path())->returns(false);
        $this->app->instance(Filesystem::class, $files);

        $this->artisan('module:remove', ['name' => $module->name, '--force' => true])
            ->assertOutputContains('could not be deleted')
            ->assertExitCode(1);
    }

    /**
     * Create a local module inside the application's base path and register it in the container.
     */
    protected function createLocalModule(string $name = 'remove-shop'): Module
    {
        $files = new Filesystem;
        $directory = $this->app->basePath("modules/{$name}");
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists("{$directory}/src");
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($directory));

        $namespace = 'Modules\\' . Str::studly($name) . '\\';
        $package = [
            'name' => "modules/{$name}",
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => [$namespace => 'src/']],
            'install-path' => $directory,
            'dist' => ['type' => 'path'],
        ];
        $files->put("{$directory}/composer.json", json_encode($package, JSON_THROW_ON_ERROR));

        $registry = new ModuleRegistry([
            $package['name'] => ['version' => '1.0.0', 'module' => PackageManifest::moduleMetadata($package)],
        ], $this->app->basePath('vendor'));

        $this->app->instance(ModuleRegistry::class, $registry);

        return $registry->findOrFail($name);
    }
}
