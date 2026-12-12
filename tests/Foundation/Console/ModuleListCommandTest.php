<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Symfony\Component\Filesystem\Path;

use function array_column;
use function dirname;
use function json_decode;
use function json_encode;

class ModuleListCommandTest extends TestCase
{
    protected Filesystem $files;

    protected string $basePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->basePath = ParallelTesting::tempDir('ModuleListCommandTest');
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

    public function testDisplaysTableAndJsonWithAllStatusesAndWarnings(): void
    {
        // 1. Enabled module: blog
        $blog = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), $blog);

        // 2. Outdated module: billing (requires blog on disk, empty in installed.json)
        $billingInstalled = [
            'name' => 'modules/billing',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.2.0',
            'require' => ['modules/blog' => '*'],
            'autoload' => ['psr-4' => ['Modules\Billing\\' => 'src/']],
        ];
        $billingDisk = [
            ...$billingInstalled,
            'require' => ['modules/blog' => '*', 'vendor/extra' => '^1.0'],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/billing/composer.json'), $billingDisk);

        // 3. Disabled module: reports
        $reports = [
            'name' => 'modules/reports',
            'type' => Module::PACKAGE_TYPE,
            'version' => '2.0.0',
            'autoload' => ['psr-4' => ['Modules\Reports\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/reports/composer.json'), $reports);

        // 4. Uninstalled module: analytics
        $this->writeModuleComposer($this->app->basePath('modules/analytics/composer.json'), [
            'name' => 'modules/analytics',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Analytics\\' => 'src/']],
        ]);

        $installed = [
            [
                ...$blog,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
            [
                ...$billingInstalled,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/billing')),
                'dist' => ['type' => 'path'],
            ],
            [
                ...$reports,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/reports')),
                'dist' => ['type' => 'path'],
            ],
        ];

        $this->files->put(
            "{$this->basePath}/vendor/composer/installed.json",
            json_encode(['packages' => $installed], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->basePath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->basePath}/vendor";
        $manifest->build();

        $registry = new ModuleRegistry($manifest->modules(), $manifest->vendorPath, ['reports', 'ghost']);

        $this->app->instance(PackageManifest::class, $manifest);
        $this->app->instance(ModuleRegistry::class, $registry);

        // Table output includes every status, sync advice, and unknown disabled warning.
        $this->artisan('module:list')
            ->expectsOutputToContain('blog')
            ->expectsOutputToContain('enabled')
            ->expectsOutputToContain('billing')
            ->expectsOutputToContain('outdated')
            ->expectsOutputToContain('reports')
            ->expectsOutputToContain('disabled')
            ->expectsOutputToContain('analytics')
            ->expectsOutputToContain('not installed')
            ->expectsOutputToContain('php artisan module:sync')
            ->expectsOutputToContain('ghost')
            ->assertExitCode(0);

        // JSON output contains only the list of modules (no warning text, no unknown disabled entries).
        $exitCode = Artisan::call('module:list', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $jsonOutput = Artisan::output();
        $this->assertStringNotContainsString('ghost', $jsonOutput);
        $this->assertStringNotContainsString('module:sync', $jsonOutput);

        $decoded = json_decode($jsonOutput, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['blog', 'billing', 'reports', 'analytics'], array_column($decoded, 'name'));
        $this->assertSame(['enabled', 'outdated', 'disabled', 'not installed'], array_column($decoded, 'status'));
        $this->assertSame(['blog'], $decoded[1]['requires']);
        $this->assertSame('modules/blog', $decoded[0]['path']);
        $this->assertSame('modules/analytics', $decoded[3]['path']);
    }

    public function testEmptyModuleListOutputsEmptyJsonAndTableNotice(): void
    {
        $this->files->put(
            "{$this->basePath}/vendor/composer/installed.json",
            json_encode(['packages' => []], JSON_THROW_ON_ERROR),
        );

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->basePath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->basePath}/vendor";
        $manifest->build();

        $this->app->instance(PackageManifest::class, $manifest);
        $this->app->instance(ModuleRegistry::class, new ModuleRegistry([], $manifest->vendorPath, ['typo']));

        $this->artisan('module:list')
            ->expectsOutputToContain('No modules found.')
            ->expectsOutputToContain('typo')
            ->assertExitCode(0);

        Artisan::call('module:list', ['--json' => true]);
        $this->assertSame([], json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR));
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
