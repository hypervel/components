<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryManifest;

class PackageDiscoverCommandTest extends TestCase
{
    use CreatesTemporaryManifest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTemporaryManifest();
    }

    public function testReportsOutdatedUninstalledAndUnknownDisabledModulesFromRebuiltManifest(): void
    {
        // Installed module "blog" exists in installed.json (not in the manifest the app booted with)
        // and its composer.json on disk differs from installed.json.
        $blogInstalled = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $blogDisk = [
            ...$blogInstalled,
            'require' => ['vendor/pkg' => '^1.0'],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), $blogDisk);

        // Uninstalled module "cart" exists on disk only.
        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);

        // Start with an empty cached manifest and an empty container ModuleRegistry.
        $this->files->put("{$this->manifestTempPath}/bootstrap/cache/packages.php", '<?php return [];');
        $manifest = $this->createTemporaryManifest([
            [
                ...$blogInstalled,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
        ], build: false);

        // Both "blog" (now installed in rebuilt manifest) and "ghost" (still unknown) are configured as disabled.
        config()->set('modules.disabled', ['blog', 'ghost']);
        $this->app->instance(PackageManifest::class, $manifest);
        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([], $manifest->vendorPath, ['blog', 'ghost']));

        $this->artisan('package:discover')
            ->expectsOutputToContain('Module [modules/blog] is out of date.')
            ->expectsOutputToContain('Module [modules/cart] is not installed.')
            ->expectsOutputToContain('php artisan module:sync')
            ->expectsOutputToContain('Disabled modules not installed: ghost.')
            ->doesntExpectOutputToContain('Disabled modules not installed: blog')
            ->assertExitCode(0);
    }

    public function testSilentWhenAllModulesAreInSyncAndDisabledNamesExist(): void
    {
        $blog = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), $blog);

        $manifest = $this->createTemporaryManifest([
            [
                ...$blog,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
        ], build: false);

        config()->set('modules.disabled', ['blog']);
        $this->app->instance(PackageManifest::class, $manifest);

        $this->artisan('package:discover')
            ->doesntExpectOutputToContain('module:sync')
            ->doesntExpectOutputToContain('Disabled modules not installed')
            ->assertExitCode(0);
    }
}
