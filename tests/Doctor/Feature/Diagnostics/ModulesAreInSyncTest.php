<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Console\Command;
use Hypervel\Doctor\Diagnostics\ModulesAreInSync;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Modules\Module;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Doctor\TestCase;
use Symfony\Component\Filesystem\Path;

use function dirname;
use function json_encode;

class ModulesAreInSyncTest extends TestCase
{
    private Filesystem $files;

    private string $tempPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->tempPath = ParallelTesting::tempDir('DoctorModulesAreInSync');
        $this->files->deleteDirectory($this->tempPath);
        $this->files->ensureDirectoryExists("{$this->tempPath}/vendor/composer");
        $this->files->ensureDirectoryExists("{$this->tempPath}/bootstrap/cache");
    }

    protected function tearDown(): void
    {
        try {
            $this->files->deleteDirectory($this->tempPath);
            $this->files->deleteDirectory($this->app->basePath('modules'));
        } finally {
            parent::tearDown();
        }
    }

    public function testSkipsWhenNoModulesExist(): void
    {
        $this->bindManifest([]);

        $result = (new ModulesAreInSync)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('modules-are-in-sync.no-modules', $result->code);
    }

    public function testPassesWhenInstalledModulesAreInSync(): void
    {
        $blog = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), $blog);

        $this->bindManifest([
            [
                ...$blog,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
        ]);

        $result = (new ModulesAreInSync)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame('modules-are-in-sync.in-sync', $result->code);
    }

    public function testFailsWhenModulesAreOutdatedOrUninstalledAndOffersLocalOnlyFix(): void
    {
        $blogInstalled = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), [
            ...$blogInstalled,
            'require' => ['vendor/pkg' => '^1.0'],
        ]);

        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);

        $this->bindManifest([
            [
                ...$blogInstalled,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
        ]);

        $result = (new ModulesAreInSync)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('modules-are-in-sync.out-of-sync', $result->code);
        $this->assertTrue($result->fixable);
        $this->assertSame([EnvironmentMode::Local], $result->fixableEnvironments);
        $this->assertStringContainsString('php artisan module:sync', (string) $result->remediation);
        $this->assertStringContainsString('composer.json', (string) $result->remediation);
        $this->assertStringContainsString('composer.lock', (string) $result->remediation);
        $this->assertStringContainsString('modules/cart (not installed)', (string) $result->details);
        $this->assertStringContainsString('modules/blog (outdated)', (string) $result->details);
    }

    public function testFixCallsModuleSyncAndReportsSuccessOrFailure(): void
    {
        $diagnostic = new ModulesAreInSync;
        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);
        $this->bindManifest([]);

        $result = $diagnostic->check();

        $syncCalled = false;
        Artisan::command('module:sync', function () use (&$syncCalled): int {
            $syncCalled = true;

            return Command::SUCCESS;
        });

        $fixResult = $diagnostic->fix($result);

        $this->assertTrue($syncCalled);
        $this->assertSame('pass', $fixResult->status->value);
        $this->assertSame('modules-are-in-sync.fix.synced', $fixResult->code);

        Artisan::command('module:sync', function (): int {
            $this->error('Composer failed.');

            return Command::FAILURE;
        });

        $failedFix = $diagnostic->fix($result);

        $this->assertSame('fail', $failedFix->status->value);
        $this->assertSame('modules-are-in-sync.fix.sync-failed', $failedFix->code);
        $this->assertStringContainsString('Composer failed.', (string) $failedFix->details);
    }

    /**
     * Bind a PackageManifest backed by this test's temporary vendor directory.
     *
     * @param list<array<string, mixed>> $packages
     */
    private function bindManifest(array $packages): void
    {
        $this->files->put(
            "{$this->tempPath}/vendor/composer/installed.json",
            json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->tempPath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->tempPath}/vendor";
        $manifest->build();

        $this->app->instance(PackageManifest::class, $manifest);
    }

    /**
     * Write a module composer.json file.
     *
     * @param array<string, mixed> $data
     */
    private function writeModuleComposer(string $path, array $data): void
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
    private function relativeInstallPath(string $target): string
    {
        return Path::makeRelative($target, "{$this->tempPath}/vendor/composer");
    }
}
