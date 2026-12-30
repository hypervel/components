<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Hypervel\Container\Container;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\DotenvManager;
use Hypervel\Tests\Integration\Generators\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

use function array_key_exists;
use function dirname;

class ConfigCacheCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected array $files = [
        'bootstrap/cache/config.php',
        'config/testconfig.php',
        '.env',
        '.env.doctor',
    ];

    protected function setUp(): void
    {
        $files = new Filesystem;

        $this->afterApplicationCreated(function () use ($files) {
            $files->ensureDirectoryExists($this->app->configPath());
        });

        $this->beforeApplicationDestroyed(function () use ($files) {
            $files->delete($this->app->configPath('testconfig.php'));
        });

        parent::setUp();
    }

    public function testConfigurationCanBeCachedSuccessfully(): void
    {
        $files = new Filesystem;
        $files->put(
            $this->app->configPath('testconfig.php'),
            <<<'PHP'
            <?php

            return [
                'string' => 'value',
                'number' => 123,
                'boolean' => true,
                'array' => ['foo', 'bar'],
                'from_env' => env('SOMETHING_FROM_ENV', 10),
                'nested' => [
                    'key' => 'value',
                ],
            ];
            PHP
        );

        $this->artisan('config:cache')
            ->assertSuccessful()
            ->assertOutputContains('Configuration cached successfully');

        $this->assertFileExists($this->app->getCachedConfigPath());
    }

    public function testConfigurationIsCachedAtomically(): void
    {
        $files = Double::for(new Filesystem)->passthru();
        $files->expects('put')->never();

        $this->app->instance('files', $files);

        $this->artisan('config:cache')->assertSuccessful();

        $this->assertFileExists($this->app->getCachedConfigPath());

        $files->received('replace')->times(1)->with($this->app->getCachedConfigPath(), Argument::type('string'), null);
    }

    public function testConfigurationCacheFailsWithNonSerializableValue(): void
    {
        $files = new Filesystem;
        $files->put(
            $this->app->configPath('testconfig.php'),
            <<<'PHP'
            <?php

            return [
                'closure' => function () {
                    return 'test';
                },
            ];
            PHP
        );

        $this->expectExceptionObject(new LogicException('Your configuration files could not be serialized because the value at "testconfig.closure" is non-serializable.'));

        (void) $this->artisan('config:cache');
    }

    public function testConfigurationCacheFailsWithNestedNonSerializableValue(): void
    {
        $files = new Filesystem;
        $files->put(
            $this->app->configPath('testconfig.php'),
            <<<'PHP'
            <?php

            return [
                'nested' => [
                    'deep' => [
                        'closure' => function () {
                            return 'test';
                        },
                    ],
                ],
            ];
            PHP
        );

        $this->expectExceptionObject(new LogicException('Your configuration files could not be serialized because the value at "testconfig.nested.deep.closure" is non-serializable.'));

        (void) $this->artisan('config:cache');
    }

    public function testExistingConfigurationCacheSurvivesSerializationFailure(): void
    {
        $files = new Filesystem;
        $cachePath = $this->app->getCachedConfigPath();
        $previousContents = "<?php return ['previous' => true];\n";
        $files->put($cachePath, $previousContents);
        $files->put(
            $this->app->configPath('testconfig.php'),
            <<<'PHP'
            <?php

            return [
                'closure' => function () {
                    return 'test';
                },
            ];
            PHP
        );

        try {
            (void) $this->artisan('config:cache');
            $this->fail('should have thrown an exception');
        } catch (LogicException) {
        }

        $this->assertSame($previousContents, $files->get($cachePath));
    }

    public function testConfigCacheDoesNotOverwriteGlobalContainerInstance(): void
    {
        $originalInstance = Container::getInstance();

        $this->artisan('config:cache')
            ->assertSuccessful();

        $this->assertSame($originalInstance, Container::getInstance());
    }

    #[TestWith(['--env', '', 'The --env option requires an environment name.'])]
    #[TestWith(['--env=doctor', 'APP_DEBUG=unknown', 'APP_DEBUG must be a boolean.'])]
    #[TestWith(['--env=doctor', 'DB_PASSWORD=private value', 'Invalid environment file'])]
    public function testStartupFailureReportsTheCauseBeforeLoggingIsAvailable(string $option, string $contents, string $error): void
    {
        (new Filesystem)->put($this->app->basePath('.env.doctor'), $contents);
        $process = new Process(
            [PHP_BINARY, $this->app->basePath('artisan'), 'config:cache', '-vvv', $option],
            $this->app->basePath(),
            [
                'HYPERVEL_AUTOLOAD_PATH' => dirname(__DIR__, 4) . '/vendor/autoload.php',
                'APP_DEBUG' => false,
            ],
        );

        $this->assertSame(1, $process->run());
        $this->assertStringContainsString($error, $process->getErrorOutput());
        $this->assertStringNotContainsString('private value', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->app->getCachedConfigPath());
    }

    public function testRebuildReadsEditedValuesWithoutInheritingTheFilesEnvironmentSelection(): void
    {
        $files = new Filesystem;
        $path = $this->app->basePath('.env');
        $files->put($path, "APP_ENV=doctor\nCACHE_BUILD_VALUE=before\nCACHE_BUILD_OVERRIDE=file\n");
        $files->put($this->app->basePath('.env.doctor'), "CACHE_BUILD_VALUE=wrong-file\n");
        $files->put($this->app->configPath('testconfig.php'), "<?php return [env('CACHE_BUILD_VALUE'), env('CACHE_BUILD_OVERRIDE')];");

        $this->withEnvironmentValues(['APP_ENV' => null, 'CACHE_BUILD_OVERRIDE' => null], function () use ($files, $path): void {
            $_ENV['CACHE_BUILD_OVERRIDE'] = 'external';
            DotenvManager::reload([$this->app->basePath()]);

            try {
                $files->put($path, "CACHE_BUILD_VALUE=after\nCACHE_BUILD_OVERRIDE=file\n");
                $this->artisan('config:cache')->assertSuccessful();

                $cached = require $this->app->getCachedConfigPath();
                $this->assertSame(['after', 'external'], $cached['testconfig']);
            } finally {
                DotenvManager::flushState();
            }
        });
    }

    public function testCachedCommandForwardsExplicitEnvironmentToItsBuildProcess(): void
    {
        $files = new Filesystem;
        $files->put($this->app->basePath('.env'), "DOCTOR_CONFIG_VALUE=default\n");
        $files->put($this->app->basePath('.env.doctor'), "DOCTOR_CONFIG_VALUE=selected\n");
        $files->put($this->app->configPath('testconfig.php'), "<?php return ['value' => env('DOCTOR_CONFIG_VALUE')];\n");

        $this->artisan('config:cache')->assertSuccessful();

        $process = new Process(
            [PHP_BINARY, $this->app->basePath('artisan'), 'config:cache', '--env=doctor'],
            $this->app->basePath(),
            [
                'HYPERVEL_AUTOLOAD_PATH' => dirname(__DIR__, 4) . '/vendor/autoload.php',
                'APP_ENV' => false,
                'DOCTOR_CONFIG_VALUE' => false,
            ],
        );
        $process->mustRun();

        $cached = require $this->app->getCachedConfigPath();
        $this->assertSame('selected', $cached['testconfig']['value']);
    }

    public function testConfigurationCacheRebuildsFromSourceWhenApplicationBootedWithExistingCachedConfig(): void
    {
        $files = new Filesystem;

        $files->put(
            $this->app->configPath('testconfig.php'),
            <<<'PHP'
            <?php

            return [
                'value' => 'alpha',
            ];
            PHP
        );

        $this->artisan('config:cache')->assertSuccessful();

        $files->put(
            $this->app->configPath('testconfig.php'),
            <<<'PHP'
            <?php

            return [
                'value' => 'beta',
            ];
            PHP
        );

        $this->artisan('config:cache')->assertSuccessful();

        $cached = require $this->app->getCachedConfigPath();

        $this->assertSame('beta', $cached['testconfig']['value']);
    }

    public function testConfigCacheSubprocessUsesTheParentsResolvedCachePath(): void
    {
        $files = new Filesystem;
        $previousCachePath = $_SERVER['APP_CONFIG_CACHE'] ?? null;
        $hadCachePath = array_key_exists('APP_CONFIG_CACHE', $_SERVER);
        $defaultCachePath = $this->app->bootstrapPath('cache/config.php');
        $alternateCachePath = $this->app->bootstrapPath('cache/config-alternate.php');
        $this->files[] = 'bootstrap/cache/config-alternate.php';
        $files->put($defaultCachePath, "<?php return ['stale' => true];\n");
        $files->put(
            $this->app->configPath('testconfig.php'),
            "<?php return ['value' => 'source'];\n",
        );
        $_SERVER['APP_CONFIG_CACHE'] = $alternateCachePath;

        try {
            $this->artisan('config:cache')->assertSuccessful();

            $cached = require $alternateCachePath;
            $this->assertSame('source', $cached['testconfig']['value']);
            $this->assertArrayNotHasKey('stale', $cached);
        } finally {
            if ($hadCachePath) {
                $_SERVER['APP_CONFIG_CACHE'] = $previousCachePath;
            } else {
                unset($_SERVER['APP_CONFIG_CACHE']);
            }
        }
    }

    public function testExistingConfigurationCacheSurvivesChildBootstrapFailure(): void
    {
        $files = new Filesystem;
        $cachePath = $this->app->getCachedConfigPath();
        $previousContents = "<?php return ['previous' => true];\n";
        $files->put($cachePath, $previousContents);
        $files->put(
            $this->app->configPath('testconfig.php'),
            "<?php throw new RuntimeException('bootstrap failed');\n",
        );

        try {
            (void) $this->artisan('config:cache');
            $this->fail('The subprocess should have failed.');
        } catch (ProcessFailedException) {
        }

        $this->assertSame($previousContents, $files->get($cachePath));
    }

    public function testConfigurationCacheReplacementPreservesExistingMode(): void
    {
        $files = new Filesystem;
        $cachePath = $this->app->getCachedConfigPath();
        $files->put($cachePath, "<?php return ['previous' => true];\n");
        chmod($cachePath, 0640);
        $files->put(
            $this->app->configPath('testconfig.php'),
            "<?php return ['value' => 'fresh'];\n",
        );

        $this->artisan('config:cache')->assertSuccessful();

        $this->assertSame(0640, fileperms($cachePath) & 0777);
        $this->assertSame('fresh', (require $cachePath)['testconfig']['value']);
    }

    public function testExistingConfigurationCacheSurvivesPublicationFailure(): void
    {
        $files = new Filesystem;
        $cachePath = $this->app->getCachedConfigPath();
        $previousContents = "<?php return ['previous' => true];\n";
        $files->put($cachePath, $previousContents);
        chmod($cachePath, 0640);
        $files->put(
            $this->app->configPath('testconfig.php'),
            "<?php return ['value' => 'fresh'];\n",
        );

        $publicationException = new RuntimeException('publication failed');
        $mock = Double::for(new Filesystem)->passthru();
        $mock->expects('replace')
            ->with($cachePath, Argument::type('string'), 0640)
            ->throws($publicationException);
        $this->app->instance(Filesystem::class, $mock);

        try {
            (void) $this->artisan('config:cache');
            $this->fail('Publication should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame($previousContents, $files->get($cachePath));
        $this->assertSame(0640, fileperms($cachePath) & 0777);
    }
}
