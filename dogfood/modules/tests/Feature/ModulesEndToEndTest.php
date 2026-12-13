<?php

declare(strict_types=1);

namespace Tests\Feature;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Symfony\Component\Process\Process;
use Tests\TestCase;

use function array_column;
use function array_filter;
use function array_merge;
use function array_values;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function is_link;
use function json_decode;
use function json_encode;
use function mkdir;
use function realpath;
use function scandir;
use function sort;
use function symlink;

class ModulesEndToEndTest extends TestCase
{
    private ?string $tempDir = null;

    protected function tearDown(): void
    {
        if ($this->tempDir !== null) {
            (new Filesystem)->deleteDirectory($this->tempDir);
            $this->tempDir = null;
        }

        parent::tearDown();
    }

    public function testModuleRoutesRespondAfterRouteCache(): void
    {
        $tempDir = $this->createTempDir('RouteCache');
        $cacheFile = $tempDir . '/routes-v7.php';

        $cacheProcess = $this->runProcess(
            [PHP_BINARY, 'artisan', 'route:cache'],
            $this->appRoot(),
            ['APP_ROUTES_CACHE' => $cacheFile],
        );

        $this->assertSame(0, $cacheProcess->getExitCode(), $cacheProcess->getOutput() . $cacheProcess->getErrorOutput());
        $this->assertFileExists($cacheFile);

        $probe = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Hypervel\Contracts\Http\Kernel::class);
            $kernel->bootstrap();

            if (! $app->routesAreCached()) {
                fwrite(STDERR, "Routes were not loaded from cache.\n");
                exit(1);
            }

            $results = [];
            foreach (['/blog', '/api/blog/posts', '/billing'] as $uri) {
                $request = Hypervel\Http\Request::create($uri, 'GET');
                $response = $kernel->handle($request);
                $results[$uri] = [
                    'status' => $response->getStatusCode(),
                    'content' => $response->getContent(),
                ];
            }

            echo json_encode($results, JSON_THROW_ON_ERROR);
            PHP;

        $probeProcess = $this->runProcess(
            [PHP_BINARY, '-r', $probe],
            $this->appRoot(),
            ['APP_ROUTES_CACHE' => $cacheFile],
        );

        $this->assertSame(0, $probeProcess->getExitCode(), $probeProcess->getOutput() . $probeProcess->getErrorOutput());

        /** @var array<string, array{status: int, content: string}> $responses */
        $responses = json_decode($probeProcess->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(200, $responses['/blog']['status']);
        $this->assertStringContainsString('<h1>Overridden Blog</h1>', $responses['/blog']['content']);
        $this->assertSame(200, $responses['/api/blog/posts']['status']);
        $this->assertSame(['title' => 'Overridden Blog', 'per_page' => 15], json_decode($responses['/api/blog/posts']['content'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(200, $responses['/billing']['status']);
        $this->assertSame('blog-posts:USD', $responses['/billing']['content']);
    }

    public function testModuleTestsRunWithoutUnrelatedModules(): void
    {
        $process = $this->runProcess(
            [PHP_BINARY, 'artisan', 'test', '--module=blog', '--without-unrelated-modules', '--no-progress'],
            $this->appRoot(),
            ['DOGFOOD_EXPECT_ISOLATED_BLOG' => '1'],
        );

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertSame(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('OK (1 test,', $output);
    }

    public function testModuleSyncAndRemoveManageRealComposerInstall(): void
    {
        $copyDir = $this->copyApplication($this->createTempDir('SyncRemove') . '/app');

        $analyticsDir = $copyDir . '/modules/analytics';
        mkdir($analyticsDir . '/src/Providers', 0777, true);

        file_put_contents($analyticsDir . '/composer.json', json_encode([
            'name' => 'modules/analytics',
            'type' => 'hypervel-module',
            'version' => '1.0.0',
            'require' => (object) [],
            'autoload' => [
                'psr-4' => [
                    'Modules\Analytics\\' => 'src/',
                ],
            ],
            'extra' => [
                'hypervel' => [
                    'providers' => ['Modules\Analytics\Providers\AnalyticsServiceProvider'],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        file_put_contents($analyticsDir . '/src/Providers/AnalyticsServiceProvider.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Modules\Analytics\Providers;

            use Hypervel\Support\ServiceProvider;

            class AnalyticsServiceProvider extends ServiceProvider
            {
            }
            PHP);

        $syncInstall = $this->runProcess([PHP_BINARY, 'artisan', 'module:sync'], $copyDir, timeout: 120);
        $this->assertSame(0, $syncInstall->getExitCode(), $syncInstall->getOutput() . $syncInstall->getErrorOutput());
        $this->assertTrue(is_link($copyDir . '/vendor/modules/analytics'));

        $modulesAfterInstall = $this->listModulesJson($copyDir);
        $this->assertSame(['analytics', 'blog', 'billing'], array_column($modulesAfterInstall, 'name'));

        $analytics = array_values(array_filter($modulesAfterInstall, static fn (array $row): bool => $row['name'] === 'analytics'))[0];
        $this->assertSame('enabled', $analytics['status']);
        $this->assertFalse($analytics['outdated']);
        $this->assertSame([], $analytics['requires']);

        /** @var array<string, mixed> $analyticsComposer */
        $analyticsComposer = json_decode((string) file_get_contents($analyticsDir . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $analyticsComposer['require'] = ['modules/blog' => '*'];
        file_put_contents($analyticsDir . '/composer.json', json_encode($analyticsComposer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $syncRequire = $this->runProcess([PHP_BINARY, 'artisan', 'module:sync'], $copyDir, timeout: 120);
        $this->assertSame(0, $syncRequire->getExitCode(), $syncRequire->getOutput() . $syncRequire->getErrorOutput());

        $modulesAfterRequire = $this->listModulesJson($copyDir);
        $this->assertSame(['blog', 'analytics', 'billing'], array_column($modulesAfterRequire, 'name'));

        $analytics = array_values(array_filter($modulesAfterRequire, static fn (array $row): bool => $row['name'] === 'analytics'))[0];
        $this->assertSame(['blog'], $analytics['requires']);
        $this->assertFalse($analytics['outdated']);

        $remove = $this->runProcess([PHP_BINARY, 'artisan', 'module:remove', 'analytics', '--force'], $copyDir, timeout: 120);
        $this->assertSame(0, $remove->getExitCode(), $remove->getOutput() . $remove->getErrorOutput());
        $this->assertDirectoryDoesNotExist($analyticsDir);

        /** @var array<string, mixed> $rootComposer */
        $rootComposer = json_decode((string) file_get_contents($copyDir . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('modules/analytics', $rootComposer['require']);

        $modulesAfterRemove = $this->listModulesJson($copyDir);
        $this->assertSame(['blog', 'billing'], array_column($modulesAfterRemove, 'name'));
    }

    public function testPhpstanChecksCleanAppAndReportsExactFourModuleViolations(): void
    {
        $tempDir = $this->createTempDir('Phpstan');

        $cleanConfig = $tempDir . '/phpstan-clean.neon';
        file_put_contents($cleanConfig, "includes:\n    - " . $this->appRoot() . "/phpstan.neon\nparameters:\n    tmpDir: {$tempDir}/cache-clean\n");

        $cleanProcess = $this->runProcess(
            [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', $cleanConfig, '--no-progress', '--memory-limit=1G', '--error-format=json'],
            $this->appRoot(),
            timeout: 120,
        );

        $this->assertSame(0, $cleanProcess->getExitCode(), $cleanProcess->getOutput() . $cleanProcess->getErrorOutput());

        /** @var array{totals: array{errors: int, file_errors: int}} $cleanResult */
        $cleanResult = json_decode($cleanProcess->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $cleanResult['totals']['errors']);
        $this->assertSame(0, $cleanResult['totals']['file_errors']);

        $copyDir = $this->copyApplication($tempDir . '/app');

        file_put_contents($copyDir . '/modules/blog/src/Support/UndeclaredDependencyViolation.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Modules\Blog\Support;

            use Modules\Billing\Contracts\BillingContract;

            class UndeclaredDependencyViolation
            {
                public function check(BillingContract $contract): void
                {
                }
            }
            PHP);

        file_put_contents($copyDir . '/app/Support/InternalAccessViolation.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Support;

            use Modules\Blog\Support\InternalHelper;

            class InternalAccessViolation
            {
                public function check(InternalHelper $helper): void
                {
                }
            }
            PHP);

        file_put_contents($copyDir . '/modules/blog/src/Support/AppDependencyViolation.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Modules\Blog\Support;

            use App\Support\AppHelper;

            class AppDependencyViolation
            {
                public function check(AppHelper $helper): void
                {
                }
            }
            PHP);

        file_put_contents($copyDir . '/modules/blog/src/Support/TableAccessViolation.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Modules\Blog\Support;

            use Hypervel\Support\Facades\DB;

            class TableAccessViolation
            {
                public function countInvoices(): int
                {
                    return DB::table('billing_invoices')->count();
                }
            }
            PHP);

        $dirtyConfig = $tempDir . '/phpstan-dirty.neon';
        file_put_contents($dirtyConfig, "includes:\n    - {$copyDir}/phpstan.neon\nparameters:\n    tmpDir: {$tempDir}/cache-dirty\n");

        $dirtyProcess = $this->runProcess(
            [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', $dirtyConfig, '--no-progress', '--memory-limit=1G', '--error-format=json'],
            $copyDir,
            timeout: 120,
        );

        $this->assertSame(1, $dirtyProcess->getExitCode(), $dirtyProcess->getOutput() . $dirtyProcess->getErrorOutput());

        /** @var array{totals: array{errors: int, file_errors: int}, files: array<string, array{messages: list<array{identifier?: string, message: string}>}>} $dirtyResult */
        $dirtyResult = json_decode($dirtyProcess->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $dirtyResult['totals']['errors'], $dirtyProcess->getOutput());

        $identifiers = [];
        foreach ($dirtyResult['files'] as $fileResult) {
            foreach ($fileResult['messages'] as $message) {
                $identifiers[] = $message['identifier'] ?? $message['message'];
            }
        }
        sort($identifiers);

        $this->assertSame([
            'hypervel.module.appDependency',
            'hypervel.module.internalAccess',
            'hypervel.module.tableAccess',
            'hypervel.module.undeclaredDependency',
        ], $identifiers, $dirtyProcess->getOutput());
    }

    /**
     * Get the root directory of this dogfood application.
     */
    private function appRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Create an isolated temporary directory for the current test.
     */
    private function createTempDir(string $suffix): string
    {
        $dir = ParallelTesting::tempDir('DogfoodModules' . $suffix);
        (new Filesystem)->deleteDirectory($dir);
        mkdir($dir, 0777, true);
        $this->tempDir = $dir;

        return $dir;
    }

    /**
     * Copy the dogfood app into a disposable directory while sharing immutable vendor packages via symlinks.
     */
    private function copyApplication(string $destination): string
    {
        $source = $this->appRoot();
        $repoRoot = (string) realpath(dirname($source, 2));
        $filesystem = new Filesystem;

        mkdir($destination, 0777, true);

        foreach (['app', 'bootstrap', 'config', 'modules', 'routes', 'storage', 'tests'] as $directory) {
            $filesystem->copyDirectory($source . '/' . $directory, $destination . '/' . $directory);
        }

        foreach (['artisan', 'composer.json', 'composer.lock', 'phpstan.neon', 'phpunit.xml'] as $file) {
            if (is_file($source . '/' . $file)) {
                $filesystem->copy($source . '/' . $file, $destination . '/' . $file);
            }
        }

        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents($destination . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $composer['repositories'][0]['url'] = $repoRoot;
        file_put_contents($destination . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $sourceVendor = $source . '/vendor';
        $destVendor = $destination . '/vendor';
        mkdir($destVendor, 0777, true);

        $filesystem->copy($sourceVendor . '/autoload.php', $destVendor . '/autoload.php');
        $filesystem->copyDirectory($sourceVendor . '/composer', $destVendor . '/composer');
        $filesystem->copyDirectory($sourceVendor . '/bin', $destVendor . '/bin');
        $filesystem->copyDirectory($sourceVendor . '/phpstan', $destVendor . '/phpstan');

        mkdir($destVendor . '/modules', 0777, true);
        foreach (['blog', 'billing'] as $module) {
            symlink('../../modules/' . $module, $destVendor . '/modules/' . $module);
        }

        foreach (scandir($sourceVendor) ?: [] as $vendor) {
            if ($vendor === '.' || $vendor === '..' || $vendor === 'autoload.php' || $vendor === 'composer' || $vendor === 'bin' || $vendor === 'modules' || $vendor === 'phpstan') {
                continue;
            }

            $vendorPath = $sourceVendor . '/' . $vendor;
            if (! is_dir($vendorPath)) {
                continue;
            }

            if ($vendor !== 'hypervel') {
                symlink($vendorPath, $destVendor . '/' . $vendor);

                continue;
            }

            mkdir($destVendor . '/hypervel', 0777, true);
            foreach (scandir($vendorPath) ?: [] as $package) {
                if ($package === '.' || $package === '..') {
                    continue;
                }

                $target = $package === 'components' ? $repoRoot : $vendorPath . '/' . $package;
                symlink($target, $destVendor . '/hypervel/' . $package);
            }
        }

        return $destination;
    }

    /**
     * Run `module:list --json` in the given application directory and decode the rows.
     *
     * @return list<array<string, mixed>>
     */
    private function listModulesJson(string $workingDirectory): array
    {
        $process = $this->runProcess([PHP_BINARY, 'artisan', 'module:list', '--json'], $workingDirectory);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        /** @var list<array<string, mixed>> $rows */
        $rows = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $rows;
    }

    /**
     * Run a subprocess with an explicit timeout.
     *
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function runProcess(array $command, string $cwd, array $env = [], int $timeout = 60): Process
    {
        $process = new Process($command, $cwd, array_merge(['COMPOSER_NO_INTERACTION' => '1'], $env));
        $process->setTimeout($timeout);
        $process->run();

        return $process;
    }
}
