<?php

declare(strict_types=1);

namespace Hypervel\Tests\Watcher;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Hypervel\Watcher\Driver\FswatchDriver;
use Hypervel\Watcher\Driver\ScanFileDriver;
use Hypervel\Watcher\Option;
use Hypervel\Watcher\WatchPath;
use Hypervel\Watcher\WatchPathType;
use InvalidArgumentException;

use function dirname;

class OptionTest extends TestCase
{
    protected string $tempDir;

    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('OptionTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);

        // Create subdirectories for is_dir() checks in fromConfig()
        mkdir($this->tempDir . '/app', 0777, true);
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/routes', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testFromConfigParsesBareDirectory(): void
    {
        $option = Option::fromConfig(['watch' => ['app']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('app', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertNull($paths[0]->pattern);
        $this->assertTrue($paths[0]->recursive);
    }

    public function testFromConfigParsesGlobWithExtension(): void
    {
        $option = Option::fromConfig(['watch' => ['config/**/*.php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('config', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('config/**/*.php', $paths[0]->pattern);
        $this->assertTrue($paths[0]->recursive);
    }

    public function testFromConfigParsesCompoundExtensionGlob(): void
    {
        $option = Option::fromConfig(['watch' => ['resources/**/*.blade.php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('resources', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('resources/**/*.blade.php', $paths[0]->pattern);
        $this->assertTrue($paths[0]->recursive);
    }

    public function testFromConfigParsesMiddleWildcard(): void
    {
        $option = Option::fromConfig(['watch' => ['app/*/Actions/*.php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('app', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('app/*/Actions/*.php', $paths[0]->pattern);
        $this->assertTrue($paths[0]->recursive);
    }

    public function testFromConfigParsesQuestionMarkGlob(): void
    {
        $option = Option::fromConfig(['watch' => ['routes/?.php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('routes', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('routes/?.php', $paths[0]->pattern);
        $this->assertFalse($paths[0]->recursive);
    }

    public function testFromConfigParsesBraceGlob(): void
    {
        $option = Option::fromConfig(['watch' => ['config/{app,queue}.php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('config', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('config/{app,queue}.php', $paths[0]->pattern);
        $this->assertFalse($paths[0]->recursive);
    }

    public function testFromConfigParsesBracketGlob(): void
    {
        $option = Option::fromConfig(['watch' => ['lang/[a-z][a-z].php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('lang', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('lang/[a-z][a-z].php', $paths[0]->pattern);
        $this->assertFalse($paths[0]->recursive);
    }

    public function testFromConfigParsesSpecificFile(): void
    {
        $option = Option::fromConfig(['watch' => ['.env']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('.env', $paths[0]->path);
        $this->assertSame(WatchPathType::File, $paths[0]->type);
        $this->assertNull($paths[0]->pattern);
        $this->assertFalse($paths[0]->recursive);
    }

    public function testFromConfigParsesDotlessFile(): void
    {
        $option = Option::fromConfig(['watch' => ['composer.json']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('composer.json', $paths[0]->path);
        $this->assertSame(WatchPathType::File, $paths[0]->type);
        $this->assertNull($paths[0]->pattern);
    }

    public function testFromConfigMergesExtraPaths(): void
    {
        $option = Option::fromConfig(
            ['watch' => ['app', '.env']],
            $this->tempDir,
            extraPaths: ['routes', 'composer.json'],
        );

        $paths = $option->getWatchPaths();
        $this->assertCount(4, $paths);
        $this->assertSame('app', $paths[0]->path);
        $this->assertSame('.env', $paths[1]->path);
        $this->assertSame('routes', $paths[2]->path);
        $this->assertSame(WatchPathType::Directory, $paths[2]->type);
        $this->assertSame('composer.json', $paths[3]->path);
    }

    public function testFromConfigDeduplicatesPaths(): void
    {
        $option = Option::fromConfig(
            ['watch' => ['app', '.env']],
            $this->tempDir,
            extraPaths: ['app', '.env'],
        );

        $paths = $option->getWatchPaths();
        $this->assertCount(2, $paths);
        $this->assertSame('app', $paths[0]->path);
        $this->assertSame('.env', $paths[1]->path);
    }

    public function testFromConfigNormalizesPathsBeforeParsingAndDeduplicating(): void
    {
        $option = Option::fromConfig([
            'watch' => [
                'app/',
                './app',
                'app/./',
                'app//',
                '.',
                './',
                './/',
                '../packages/foo/',
                'app/../outside/',
                'app//*.php',
                './app/*.php',
                'app/./*.php',
            ],
        ], $this->tempDir);

        $paths = $option->getWatchPaths();

        $this->assertCount(5, $paths);
        $this->assertSame('app', $paths[0]->path);
        $this->assertSame('.', $paths[1]->path);
        $this->assertSame('../packages/foo', $paths[2]->path);
        $this->assertSame('app/../outside', $paths[3]->path);
        $this->assertSame('app', $paths[4]->path);
        $this->assertSame('app/*.php', $paths[4]->pattern);
    }

    public function testFromConfigUsesDirectoryBeforeWildcardAsGlobBase(): void
    {
        $option = Option::fromConfig([
            'watch' => ['.env*', 'app/Foo*.php'],
        ], $this->tempDir);

        $paths = $option->getWatchPaths();

        $this->assertSame('.', $paths[0]->path);
        $this->assertSame('.env*', $paths[0]->pattern);
        $this->assertFalse($paths[0]->recursive);
        $this->assertSame('app', $paths[1]->path);
        $this->assertSame('app/Foo*.php', $paths[1]->pattern);
        $this->assertFalse($paths[1]->recursive);
    }

    public function testFromConfigRejectsAnEmptyWatchEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Watcher paths must not be empty.');

        Option::fromConfig(['watch' => ['']], $this->tempDir);
    }

    public function testFromConfigRejectsAnAbsoluteWatchEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Watcher paths must be relative to the project root.');

        Option::fromConfig(['watch' => ['/app']], $this->tempDir);
    }

    public function testFromConfigRequiresAtLeastOneWatchPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The watcher requires at least one watch path.');

        Option::fromConfig([], $this->tempDir);
    }

    public function testFromConfigRejectsAnExplicitlyEmptyWatchList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The watcher requires at least one watch path.');

        Option::fromConfig(['watch' => []], $this->tempDir);
    }

    public function testFromConfigAcceptsCommandLinePathsWithoutConfiguredPaths(): void
    {
        $option = Option::fromConfig([], $this->tempDir, extraPaths: ['app']);

        $this->assertSame('app', $option->getWatchPaths()[0]->path);
    }

    public function testFromConfigUsesDefaultDriver(): void
    {
        $option = Option::fromConfig(['watch' => ['.env']], $this->tempDir);

        $this->assertSame(ScanFileDriver::class, $option->getDriver());
    }

    public function testFromConfigUsesConfiguredDriver(): void
    {
        $option = Option::fromConfig([
            'driver' => FswatchDriver::class,
            'watch' => ['.env'],
        ], $this->tempDir);

        $this->assertSame(FswatchDriver::class, $option->getDriver());
    }

    public function testFromConfigUsesDefaultScanInterval(): void
    {
        $option = Option::fromConfig(['watch' => ['.env']], $this->tempDir);

        $this->assertSame(2000, $option->getScanInterval());
    }

    public function testShippedConfigMatchesSourceDefaults(): void
    {
        $config = require dirname(__DIR__, 2) . '/src/watcher/config/watcher.php';
        $option = Option::fromConfig(['watch' => ['.env']], $this->tempDir);

        $this->assertSame($option->getDriver(), $config['driver']);
        $this->assertSame($option->getScanInterval(), $config['scan_interval']);
    }

    public function testFromConfigUsesConfiguredScanInterval(): void
    {
        $option = Option::fromConfig([
            'watch' => ['.env'],
            'scan_interval' => 1500,
        ], $this->tempDir);

        $this->assertSame(1500, $option->getScanInterval());
    }

    public function testConstructorRejectsNonPositiveScanInterval(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The watcher scan interval must be greater than 0.');

        new Option($this->tempDir, scanInterval: 0);
    }

    public function testFromConfigRejectsNonPositiveScanInterval(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The watcher scan interval must be greater than 0.');

        Option::fromConfig([
            'watch' => ['.env'],
            'scan_interval' => -1,
        ], $this->tempDir);
    }

    public function testScanIntervalSecondsConversion(): void
    {
        $option = new Option($this->tempDir, scanInterval: 2000);
        $this->assertSame(2.0, $option->getScanIntervalSeconds());

        $option = new Option($this->tempDir, scanInterval: 1500);
        $this->assertSame(1.5, $option->getScanIntervalSeconds());
    }

    public function testGetDirectoryPathsFiltersCorrectly(): void
    {
        $option = new Option($this->tempDir, watchPaths: [
            new WatchPath('app', WatchPathType::Directory),
            new WatchPath('.env', WatchPathType::File),
            new WatchPath('config', WatchPathType::Directory, 'config/**/*.php'),
        ]);

        $dirs = $option->getDirectoryPaths();
        $this->assertCount(2, $dirs);
        $this->assertSame('app', $dirs[0]->path);
        $this->assertSame('config', $dirs[1]->path);
    }

    public function testGetFilePathsFiltersCorrectly(): void
    {
        $option = new Option($this->tempDir, watchPaths: [
            new WatchPath('app', WatchPathType::Directory),
            new WatchPath('.env', WatchPathType::File),
            new WatchPath('composer.json', WatchPathType::File),
        ]);

        $files = $option->getFilePaths();
        $this->assertCount(2, $files);
        $this->assertSame('.env', $files[0]->path);
        $this->assertSame('composer.json', $files[1]->path);
    }

    public function testGlobWithNoBaseDir(): void
    {
        $option = Option::fromConfig(['watch' => ['**/*.php']], $this->tempDir);

        $paths = $option->getWatchPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('.', $paths[0]->path);
        $this->assertSame(WatchPathType::Directory, $paths[0]->type);
        $this->assertSame('**/*.php', $paths[0]->pattern);
        $this->assertTrue($paths[0]->recursive);
    }

    public function testConstructorDirectlyWithWatchPaths(): void
    {
        $watchPaths = [
            new WatchPath('app', WatchPathType::Directory),
            new WatchPath('.env', WatchPathType::File),
        ];

        $option = new Option(
            $this->tempDir,
            driver: FswatchDriver::class,
            watchPaths: $watchPaths,
            scanInterval: 500,
        );

        $this->assertSame(FswatchDriver::class, $option->getDriver());
        $this->assertSame($watchPaths, $option->getWatchPaths());
        $this->assertSame(500, $option->getScanInterval());
        $this->assertSame(0.5, $option->getScanIntervalSeconds());
    }
}
