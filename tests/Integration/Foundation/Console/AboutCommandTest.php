<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\AboutCommand;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithEnv;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\Assert;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\DataProvider;

use function Hypervel\Testbench\remote;
use function is_readable;
use function json_decode;
use function str_repeat;
use function swoole_version;

class AboutCommandTest extends TestCase
{
    protected string $directory;

    /**
     * Prepare an isolated bootstrap directory for cache checks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('AboutCommandTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->directory);
        $files->ensureDirectoryExists($this->directory);
    }

    /**
     * Remove the temporary bootstrap directory.
     */
    protected function tearDown(): void
    {
        try {
            (new Filesystem)->deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    #[WithEnv('APP_URL', 'http://localhost')]
    public function testItCanDisplayAboutCommandAsJson(): void
    {
        $process = remote('about --json', ['APP_ENV' => 'local', 'APP_DEBUG' => 'true'])->mustRun();

        tap(json_decode($process->getOutput(), true), function (array $output): void {
            Assert::assertArraySubset([
                'application_name' => 'Testbench',
                'php_version' => PHP_VERSION,
                'swoole_version' => swoole_version(),
                'environment' => 'local',
                'debug_mode' => true,
                'url' => 'localhost',
                'maintenance_mode' => false,
            ], $output['environment']);

            Assert::assertArraySubset([
                'config' => false,
                'events' => false,
                'routes' => false,
            ], $output['cache']);

            Assert::assertArraySubset([
                'broadcasting' => 'log',
                'cache' => 'database',
                'database' => 'testing',
                'logs' => ['single'],
                'mail' => 'log',
                'queue' => 'sync',
                'session' => 'cookie',
            ], $output['drivers']);
        });
    }

    public function testItPreservesApplicationAndPackageValuesInJson(): void
    {
        config(['app.url' => null]);
        AboutCommand::add('My Package', [
            'Requires PHP' => '>=8.5 <9.0',
            'Status' => Str::of('<fg=green;options=bold>ENABLED</>'),
            '9200' => 'Active',
        ]);
        $output = $this->artisan(AboutCommand::class, ['--json' => null])->assertSuccessful()->json();

        $this->assertSame('', $output['environment']['url']);
        $this->assertSame('>=8.5 <9.0', $output['my_package']['requires_php']);
        $this->assertSame('ENABLED', $output['my_package']['status']);
        $this->assertSame('Active', $output['my_package'][9200]);
    }

    #[DataProvider('proxyCacheStates')]
    public function testItReportsWhetherAopProxiesAreCached(bool $cached): void
    {
        $this->app->useBootstrapPath($this->directory);

        if ($cached) {
            $files = new Filesystem;
            $files->ensureDirectoryExists($this->app->bootstrapPath('cache/aop'));
            $files->put($this->app->bootstrapPath('cache/aop/Example.proxy.php'), '<?php');
        }

        $output = $this->artisan(AboutCommand::class, ['--json' => null])->assertSuccessful()->json();

        $this->assertSame($cached, $output['cache']['aop_proxies']);
    }

    /**
     * Provide empty and populated proxy caches.
     */
    public static function proxyCacheStates(): array
    {
        return ['empty' => [false], 'populated' => [true]];
    }

    #[WithEnv('VIEW_COMPILED_PATH', __DIR__ . '/Fixtures/compiled-views')]
    public function testItRespectsCustomPathForCompiledViews(): void
    {
        $process = remote('about --json', ['APP_ENV' => 'local'])->mustRun();

        tap(json_decode($process->getOutput(), true), static function (array $output) {
            Assert::assertArraySubset([
                'views' => true,
            ], $output['cache']);
        });
    }

    public function testItReportsUnknownWhenTheCompiledViewLookupFails(): void
    {
        config(['view.compiled' => str_repeat('a', PHP_MAXPATHLEN + 1)]);

        $output = $this->artisan('about', ['--json' => true])->assertSuccessful()->json();
        $this->assertNull($output['cache']['views']);
        $this->artisan('about', ['--only' => 'cache'])->assertSuccessful()->assertOutputContains('UNKNOWN');
    }

    public function testItDistinguishesAnUnreadableDirectoryFromAnEmptyOne(): void
    {
        config(['view.compiled' => $this->directory]);
        $this->assertFalse($this->artisan('about', ['--json' => true])->assertSuccessful()->json()['cache']['views']);

        chmod($this->directory, 0100);
        try {
            if (is_readable($this->directory)) {
                $this->markTestSkipped('This user can read directories without read permission.');
            }

            $this->assertNull($this->artisan('about', ['--json' => true])->assertSuccessful()->json()['cache']['views']);
        } finally {
            chmod($this->directory, 0700);
        }
    }

    public function testItReportsCompiledViewsWhenCached(): void
    {
        remote('view:cache')->mustRun();

        $process = remote('about --json', ['APP_ENV' => 'local'])->mustRun();

        tap(json_decode($process->getOutput(), true), static function (array $output) {
            Assert::assertArraySubset([
                'views' => true,
            ], $output['cache']);
        });
    }
}
