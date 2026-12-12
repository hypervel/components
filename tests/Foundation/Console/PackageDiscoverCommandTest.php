<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Symfony\Component\Filesystem\Path;

use function dirname;
use function json_encode;

class PackageDiscoverCommandTest extends TestCase
{
    protected Filesystem $files;

    protected string $basePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->basePath = ParallelTesting::tempDir('PackageDiscoverCommandTest');
        $this->files->deleteDirectory($this->basePath);
        $this->files->ensureDirectoryExists("{$this->basePath}/vendor/composer");
        $this->files->ensureDirectoryExists("{$this->basePath}/bootstrap/cache");
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->basePath);
        $this->files->deleteDirectory($this->app->basePath('modules'));

        parent::tearDown();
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
        $this->files->put("{$this->basePath}/bootstrap/cache/packages.php", '<?php return [];');
        $this->files->put(
            "{$this->basePath}/vendor/composer/installed.json",
            json_encode([
                'packages' => [
                    [
                        ...$blogInstalled,
                        'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                        'dist' => ['type' => 'path'],
                    ],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->basePath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->basePath}/vendor";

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

        $this->files->put(
            "{$this->basePath}/vendor/composer/installed.json",
            json_encode([
                'packages' => [
                    [
                        ...$blog,
                        'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                        'dist' => ['type' => 'path'],
                    ],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->basePath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->basePath}/vendor";

        config()->set('modules.disabled', ['blog']);
        $this->app->instance(PackageManifest::class, $manifest);

        $this->artisan('package:discover')
            ->doesntExpectOutputToContain('module:sync')
            ->doesntExpectOutputToContain('Disabled modules not installed')
            ->assertExitCode(0);
    }

    /**
     * Write a module composer.json file.
     *
     * @param array<string, mixed> $data
     */
    protected function writeModuleComposer(string $path, array $data): void
    {
        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->put(
            $path,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Compute a relative path from the temp vendor/composer directory to a target path.
     */
    protected function relativeInstallPath(string $target): string
    {
        return Path::makeRelative($target, "{$this->basePath}/vendor/composer");
    }
}
