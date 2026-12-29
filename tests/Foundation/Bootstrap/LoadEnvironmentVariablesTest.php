<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Bootstrap;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\LoadEnvironmentVariables;
use Hypervel\Support\DotenvManager;
use Hypervel\Support\Env;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function dirname;
use function file_put_contents;
use function getenv;
use function is_dir;
use function putenv;

class LoadEnvironmentVariablesTest extends TestCase
{
    private string|false $originalAppEnvPutenv;

    private mixed $originalAppEnvServer;

    private mixed $originalAppEnvEnv;

    private array $originalArgv;

    protected function setUp(): void
    {
        parent::setUp();

        // Save original state.
        $this->originalAppEnvPutenv = getenv('APP_ENV');
        $this->originalAppEnvServer = $_SERVER['APP_ENV'] ?? null;
        $this->originalAppEnvEnv = $_ENV['APP_ENV'] ?? null;
        $this->originalArgv = $_SERVER['argv'] ?? [];

        // Clear APP_ENV so the bootstrapper starts clean.
        unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);
        putenv('APP_ENV');

        DotenvManager::flushState();
        Env::flushState();
    }

    protected function tearDown(): void
    {
        unset($_ENV['FOO'], $_SERVER['FOO']);
        putenv('FOO');

        DotenvManager::flushState();
        Env::flushState();

        // Restore original APP_ENV state.
        if ($this->originalAppEnvPutenv !== false) {
            putenv('APP_ENV=' . $this->originalAppEnvPutenv);
        } else {
            putenv('APP_ENV');
        }

        if ($this->originalAppEnvServer !== null) {
            $_SERVER['APP_ENV'] = $this->originalAppEnvServer;
        } else {
            unset($_SERVER['APP_ENV']);
        }

        if ($this->originalAppEnvEnv !== null) {
            $_ENV['APP_ENV'] = $this->originalAppEnvEnv;
        } else {
            unset($_ENV['APP_ENV']);
        }

        $_SERVER['argv'] = $this->originalArgv;

        parent::tearDown();
    }

    public function testCanLoad(): void
    {
        $this->expectOutputString('');

        $app = new Application;
        $app->useEnvironmentPath(__DIR__ . '/../Fixtures/envs');

        (new LoadEnvironmentVariables)->bootstrap($app);

        $this->assertSame('BAR', env('FOO'));
        $this->assertSame('BAR', getenv('FOO'));
        $this->assertSame('BAR', $_ENV['FOO']);
        $this->assertSame('BAR', $_SERVER['FOO']);
    }

    public function testCanFailSilent(): void
    {
        $this->expectOutputString('');

        $app = new Application;
        $app->useEnvironmentPath(__DIR__ . '/../Fixtures/envs');
        $app->loadEnvironmentFrom('BAD_FILE');

        (new LoadEnvironmentVariables)->bootstrap($app);
    }

    public function testLoadsDefaultEnvFile(): void
    {
        $app = $this->createApp();

        (new LoadEnvironmentVariables)->bootstrap($app);

        $this->assertSame('Hypervel', env('APP_NAME'));
        $this->assertSame('default_value', env('TEST_KEY'));
    }

    #[DataProvider('cachedEnvironmentSelections')]
    public function testSkipsLoadingButSelectsEnvironmentWhenConfigIsCached(?string $environment, ?string $option, string $file): void
    {
        $tempDir = ParallelTesting::tempDir('LoadEnvVarsTest');
        $filesystem = new Filesystem;

        // Copy fixture .env files to a temp dir so getCachedConfigPath()
        // writes to temp instead of the test source tree.
        $filesystem->deleteDirectory($tempDir);
        $filesystem->copyDirectory(__DIR__ . '/../Fixtures/envs', $tempDir);

        try {
            $filesystem->put($tempDir . '/.env.0', 'APP_NAME=Zero');
            $app = new Application($tempDir);
            $app->setRunningInConsole(true);
            $_SERVER['argv'] = ['artisan'];

            if ($environment !== null) {
                $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $environment;
                putenv('APP_ENV=' . $environment);
            }

            if ($option !== null) {
                $_SERVER['argv'][] = '--env=' . $option;
            }

            // Create a fake cached config file so configurationIsCached() returns true.
            $cachePath = $app->getCachedConfigPath();
            $cacheDir = dirname($cachePath);

            if (! is_dir($cacheDir)) {
                mkdir($cacheDir, 0755, true);
            }

            file_put_contents($cachePath, '<?php return [];');

            (new LoadEnvironmentVariables)->bootstrap($app);

            // Env vars should NOT be loaded since config is cached.
            $this->assertNull(env('APP_NAME'));
            $this->assertNull(env('TEST_KEY'));
            $this->assertSame($tempDir . '/' . $file, $app->environmentFilePath());
            if ($option !== null) {
                $this->assertSame($option, $app->detectEnvironment(fn () => 'fallback'));
            }
        } finally {
            $filesystem->deleteDirectory($tempDir);
        }
    }

    /**
     * Provide environment-file selection with cached configuration.
     */
    public static function cachedEnvironmentSelections(): array
    {
        return [
            'default' => [null, null, '.env'],
            'external environment' => ['testing', null, '.env.testing'],
            'external zero' => ['0', null, '.env.0'],
            'explicit zero' => ['testing', '0', '.env.0'],
            'explicit environment wins' => ['production', 'testing', '.env.testing'],
            'missing explicit environment uses base file' => ['testing', 'stage', '.env'],
        ];
    }

    public function testMissingExplicitEnvironmentDoesNotLoadAnotherEnvironmentsFile(): void
    {
        $_SERVER['argv'] = ['artisan', 'serve', '--env=stage'];
        $_SERVER['APP_ENV'] = 'testing';
        $app = $this->createApp();
        $app->setRunningInConsole(false);

        (new LoadEnvironmentVariables)->bootstrap($app);

        $this->assertSame('default_value', env('TEST_KEY'));
        $this->assertSame('stage', $app->detectEnvironment(fn () => 'production'));
    }

    public function testZeroIsAValidEnvironmentDirectoryAndFilename(): void
    {
        $app = $this->createApp()->useEnvironmentPath('0')->loadEnvironmentFrom('0');

        $this->assertSame('0/0', $app->environmentFilePath());
    }

    public function testEmptyEnvironmentDirectoryIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createApp()->useEnvironmentPath('');
    }

    public function testBlankEnvironmentFilenameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createApp()->loadEnvironmentFrom('  ');
    }

    public function testLoadsPerEnvironmentFile(): void
    {
        // Set APP_ENV so the bootstrapper finds .env.testing.
        $_SERVER['APP_ENV'] = 'testing';
        $_ENV['APP_ENV'] = 'testing';
        putenv('APP_ENV=testing');

        $app = $this->createApp();

        (new LoadEnvironmentVariables)->bootstrap($app);

        $this->assertSame('HypervelTesting', env('APP_NAME'));
        $this->assertSame('testing_value', env('TEST_KEY'));
    }

    public function testFallsBackToDefaultWhenPerEnvironmentFileMissing(): void
    {
        $_SERVER['APP_ENV'] = 'nonexistent';
        $_ENV['APP_ENV'] = 'nonexistent';
        putenv('APP_ENV=nonexistent');

        $app = $this->createApp();

        (new LoadEnvironmentVariables)->bootstrap($app);

        // .env.nonexistent doesn't exist, so falls back to .env.
        $this->assertSame('Hypervel', env('APP_NAME'));
        $this->assertSame('default_value', env('TEST_KEY'));
    }

    public function testPopulatesDotenvManagerCachedValues(): void
    {
        $app = $this->createApp();

        (new LoadEnvironmentVariables)->bootstrap($app);

        // After bootstrap, DotenvManager should track loaded keys
        // so reload() can clean them up. Verify by reloading with a
        // different env file and checking the old keys are gone.
        DotenvManager::reload(
            [__DIR__ . '/../Fixtures/envs'],
            '.env.testing'
        );

        $this->assertSame('HypervelTesting', env('APP_NAME'));
        $this->assertSame('testing_value', env('TEST_KEY'));
    }

    public function testNoErrorWhenEnvFileMissing(): void
    {
        $app = new Application(__DIR__ . '/../Fixtures/envs/nonexistent');

        // Should not throw — safeLoad handles missing files gracefully.
        (new LoadEnvironmentVariables)->bootstrap($app);

        $this->assertNull(env('APP_NAME'));
    }

    #[DataProvider('commandModes')]
    public function testEnvCliOptionOverridesEnvironmentFile(string $command, bool $runningInConsole): void
    {
        $_SERVER['argv'] = ['artisan', $command, '--env=testing'];

        $app = $this->createApp();
        $app->setRunningInConsole($runningInConsole);

        (new LoadEnvironmentVariables)->bootstrap($app);

        $this->assertSame('HypervelTesting', env('APP_NAME'));
        $this->assertSame('testing_value', env('TEST_KEY'));
        $this->assertSame('.env.testing', $app->environmentFile());
        $this->assertSame('testing', $app->detectEnvironment(fn (): string => 'production'));
        $this->assertSame($runningInConsole, $app->runningInConsole());
    }

    /**
     * Provide console and HTTP-mode startup commands.
     */
    public static function commandModes(): array
    {
        return [
            'console command' => ['about', true],
            'HTTP server' => ['serve', false],
            'watcher' => ['watch', false],
        ];
    }

    public function testMalformedEnvironmentFileThrowsWithoutExposingItsContents(): void
    {
        $app = $this->createApp();
        $app->loadEnvironmentFrom('.env.malformed');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Invalid environment file [{$app->environmentFilePath()}]. Check the Dotenv syntax.");

        (new LoadEnvironmentVariables)->bootstrap($app);
    }

    protected function createApp(): Application
    {
        return new Application(__DIR__ . '/../Fixtures/envs');
    }
}
