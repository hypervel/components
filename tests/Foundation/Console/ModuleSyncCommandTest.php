<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Composer;
use Hypervel\Support\Modules\Module;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Symfony\Component\Filesystem\Path;

use function dirname;
use function json_decode;
use function json_encode;

class ModuleSyncCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected Filesystem $files;

    protected string $basePath;

    protected ?string $originalComposer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->basePath = ParallelTesting::tempDir('ModuleSyncCommandTest');
        $this->files->deleteDirectory($this->basePath);
        $this->files->ensureDirectoryExists("{$this->basePath}/vendor/composer");
        $this->files->ensureDirectoryExists("{$this->basePath}/bootstrap/cache");

        $composerPath = $this->app->basePath('composer.json');

        if ($this->files->isFile($composerPath)) {
            $this->originalComposer = $this->files->get($composerPath);
        }
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->basePath);
        $this->files->deleteDirectory($this->app->basePath('modules'));

        $composerPath = $this->app->basePath('composer.json');

        if ($this->originalComposer !== null) {
            $this->files->replace($composerPath, $this->originalComposer);
        } else {
            $this->files->delete($composerPath);
        }

        parent::tearDown();
    }

    public function testReportsNothingToDoWhenAllModulesAreInSync(): void
    {
        $manifest = $this->createManifest([]);
        $this->app->instance(PackageManifest::class, $manifest);

        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:sync')
            ->expectsOutputToContain('All modules are in sync.')
            ->assertExitCode(0);

        $composer->unused();
    }

    public function testRequiresUninstalledAndOutdatedModulesInOneCallAndRebuildsManifest(): void
    {
        $this->writeRootComposer(['name' => 'test/app', 'require' => ['php' => '^8.4']]);

        // Uninstalled local module under BASE_PATH/modules/cart
        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);

        // Outdated installed local module under BASE_PATH/modules/shop
        $this->writeModuleComposer($this->app->basePath('modules/shop/composer.json'), [
            'name' => 'modules/shop',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'require' => ['modules/cart' => '*'],
            'autoload' => ['psr-4' => ['Modules\Shop\\' => 'src/']],
        ]);

        $installedBefore = [
            [
                'name' => 'modules/shop',
                'type' => Module::PACKAGE_TYPE,
                'version' => '1.0.0',
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/shop')),
                'dist' => ['type' => 'path'],
                'require' => [],
                'autoload' => ['psr-4' => ['Modules\Shop\\' => 'src/']],
            ],
        ];

        $manifest = $this->createManifest($installedBefore);
        $this->app->instance(PackageManifest::class, $manifest);

        $composer = Double::for(new Composer($this->files, $this->app->basePath()))->passthru();
        $composer->expects('requirePackages')
            ->times(1)
            ->with(['modules/cart:*', 'modules/shop:*'], false, Argument::any())
            ->resolves(function (): bool {
                // Simulate Composer updating installed.json during requirePackages().
                $this->writeInstalledJson([
                    [
                        'name' => 'modules/cart',
                        'type' => Module::PACKAGE_TYPE,
                        'version' => '1.0.0',
                        'install-path' => $this->relativeInstallPath($this->app->basePath('modules/cart')),
                        'dist' => ['type' => 'path'],
                        'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
                    ],
                    [
                        'name' => 'modules/shop',
                        'type' => Module::PACKAGE_TYPE,
                        'version' => '1.0.0',
                        'install-path' => $this->relativeInstallPath($this->app->basePath('modules/shop')),
                        'dist' => ['type' => 'path'],
                        'require' => ['modules/cart' => '*'],
                        'autoload' => ['psr-4' => ['Modules\Shop\\' => 'src/']],
                    ],
                ]);

                return true;
            });

        $this->app->instance('composer', $composer);

        $this->artisan('module:sync')
            ->expectsOutputToContain('modules/cart')
            ->expectsOutputToContain('INSTALLED')
            ->expectsOutputToContain('modules/shop')
            ->expectsOutputToContain('UPDATED')
            ->assertExitCode(0);

        $rootComposer = json_decode($this->files->get($this->app->basePath('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            ['type' => 'path', 'url' => 'modules/*', 'options' => ['symlink' => true]],
        ], $rootComposer['repositories']);

        // The container's manifest was rebuilt in-process so subsequent checks see clean state.
        $this->assertSame([], $manifest->outdatedModules());
        $this->assertSame([], $manifest->uninstalledModules($this->app->basePath('modules')));
        $this->assertArrayHasKey('modules/cart', $manifest->modules());
    }

    public function testAddsPathRepositoryOnceForListAndKeyedRepositories(): void
    {
        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);

        // 1. List repositories: adds once, does not duplicate when already present.
        $this->writeRootComposer([
            'name' => 'test/app',
            'repositories' => [
                ['type' => 'vcs', 'url' => 'https://example.com/repo'],
            ],
        ]);

        $manifest = $this->createManifest([]);
        $this->app->instance(PackageManifest::class, $manifest);

        $composer = Double::for(new Composer($this->files, $this->app->basePath()))->passthru();
        $composer->expects('requirePackages')->times(2)->returns(true);
        $this->app->instance('composer', $composer);

        $this->artisan('module:sync')->assertExitCode(0);
        $this->artisan('module:sync')->assertExitCode(0);

        $listComposer = json_decode($this->files->get($this->app->basePath('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $listComposer['repositories']);
        $this->assertSame('modules/*', $listComposer['repositories'][1]['url']);

        // 2. Keyed repositories: adds under a named key without duplicating on re-run.
        $this->writeRootComposer([
            'name' => 'test/app',
            'repositories' => [
                'packagist.org' => false,
                'modules' => ['type' => 'vcs', 'url' => 'https://example.com/other'],
            ],
        ]);

        $composer2 = Double::for(new Composer($this->files, $this->app->basePath()))->passthru();
        $composer2->expects('requirePackages')->times(2)->returns(true);
        $this->app->instance('composer', $composer2);

        $this->artisan('module:sync')->assertExitCode(0);
        $this->artisan('module:sync')->assertExitCode(0);

        $keyedComposer = json_decode($this->files->get($this->app->basePath('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(3, $keyedComposer['repositories']);
        $this->assertSame('modules/*', $keyedComposer['repositories']['modules-1']['url']);
    }

    public function testReturnsFailureWhenComposerFails(): void
    {
        $this->writeRootComposer(['name' => 'test/app']);
        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);

        $manifest = $this->createManifest([]);
        $this->app->instance(PackageManifest::class, $manifest);

        $composer = Double::for(new Composer($this->files, $this->app->basePath()))->passthru();
        $composer->expects('requirePackages')->times(1)->returns(false);
        $this->app->instance('composer', $composer);

        $this->artisan('module:sync')
            ->expectsOutputToContain('Failed to sync modules with Composer.')
            ->assertExitCode(1);
    }

    public function testFailsWhenWildcardDontDiscoverIsConfigured(): void
    {
        $this->writeRootComposer([
            'name' => 'test/app',
            'extra' => ['hypervel' => ['dont-discover' => ['*']]],
        ]);

        $composer = Double::for(Composer::class)->strict();
        $this->app->instance('composer', $composer);

        $this->artisan('module:sync')
            ->expectsOutputToContain('package discovery')
            ->assertExitCode(1);

        $composer->unused();
    }

    /**
     * Write root composer.json in the testbench base path.
     *
     * @param array<string, mixed> $data
     */
    protected function writeRootComposer(array $data): void
    {
        $this->files->put(
            $this->app->basePath('composer.json'),
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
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
     * Create a PackageManifest backed by this test's temporary vendor directory.
     *
     * @param list<array<string, mixed>> $installedPackages
     */
    protected function createManifest(array $installedPackages): PackageManifest
    {
        $this->writeInstalledJson($installedPackages);

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->basePath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->basePath}/vendor";
        $manifest->build();

        return $manifest;
    }

    /**
     * Write Composer's installed.json in the temporary vendor directory.
     *
     * @param list<array<string, mixed>> $packages
     */
    protected function writeInstalledJson(array $packages): void
    {
        $this->files->put(
            "{$this->basePath}/vendor/composer/installed.json",
            json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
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
