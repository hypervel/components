<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Symfony\Component\Process\Process;

use function array_column;
use function dirname;
use function json_decode;
use function trim;

class PackageCommandTest extends TestCase
{
    public function testCacheCommandsUseThePackageEntryAndTheParentsRuntime(): void
    {
        $files = new Filesystem;
        $root = ParallelTesting::tempDir('package-cli');
        $runtime = $root . '/worker';
        $binary = dirname(__DIR__, 3) . '/src/testing/bin/hypervel';
        $files->deleteDirectory($root);

        try {
            $files->ensureDirectoryExists($root . '/tests');
            $files->put($root . '/composer.json', '{"name":"test/package"}');
            $files->put($root . '/tests/app.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                use Hypervel\Foundation\Application;
                use Hypervel\Foundation\Configuration\Routing;
                use Hypervel\Routing\Router;

                return static fn (string $runtimePath): Application => Application::configure($runtimePath)
                    ->booting(static function (Application $app): void {
                        $app->make(Routing::class)->beforeLoadingRoutes(static function (Router $router): void {
                            $router->get('/ready', static fn () => 'ready')->name('ready');
                        });
                    })
                    ->create();
                PHP);
            $files->ensureDirectoryExists($runtime . '/config');
            $files->put($runtime . '/config/probe.php', "<?php return ['value' => 'worker'];");
            $environment = [
                'HYPERVEL_PACKAGE_RUNTIME' => $runtime,
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => false,
                'COMPOSER_VENDOR_DIR' => dirname(__DIR__, 3) . '/vendor',
            ];

            (new Process([PHP_BINARY, $binary, 'config:cache'], $root, $environment))->mustRun();
            $files->delete($runtime . '/config/probe.php');
            $read = new Process([PHP_BINARY, $binary, 'config:show', 'probe.value', '--json'], $root, $environment);
            $this->assertSame('"worker"', trim($read->mustRun()->getOutput()));

            $environment['HYPERVEL_PACKAGE_RUNTIME'] = false;
            (new Process([PHP_BINARY, $binary, 'route:cache'], $root, $environment))->mustRun();
            $files->replaceInFile('/ready', '/changed', $root . '/tests/app.php');
            $routes = new Process([PHP_BINARY, $binary, 'route:list', '--json'], $root, $environment);
            $this->assertContains('ready', array_column(json_decode($routes->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR), 'uri'));
            $this->assertDirectoryDoesNotExist($root . '/bootstrap');

            (new Process([PHP_BINARY, $binary, 'migrate', '--force'], $root, $environment))->mustRun();
            $this->assertFileExists($root . '/.cache/hypervel/cli/database/database.sqlite');

            $files->ensureDirectoryExists($root . '/modules/billing');
            $files->put($root . '/modules/billing/composer.json', '{"name":"test/billing","type":"hypervel-module"}');
            $modules = new Process([PHP_BINARY, $binary, 'module:list', '--json'], $root, $environment);
            $rows = json_decode($modules->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertContains('modules/billing', array_column($rows, 'path'));

            $files->ensureDirectoryExists($root . '/database/migrations');
            $files->put($root . '/database/migrations/2026_01_01_000000_create_probe.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                use Hypervel\Database\Migrations\Migration;

                return new class extends Migration {
                    public function up(): void
                    {
                        touch(__DIR__ . '/ran');
                    }
                };
                PHP);
            (new Process([PHP_BINARY, $binary, 'migrate', '--force', '--path=database/migrations'], $root, $environment))->mustRun();
            $this->assertFileExists($root . '/database/migrations/ran');
        } finally {
            $files->deleteDirectory($root);
        }
    }
}
