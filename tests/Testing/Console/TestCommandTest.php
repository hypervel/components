<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Console;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Hypervel\Console\Application as HypervelConsoleApplication;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Env;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\Foundation\Console\TestCommand as PackageTestCommand;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\Console\TestCommand;
use Hypervel\Testing\Coverage;
use Hypervel\Testing\ParallelRunner;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Testing\Profile\ProfileExtension;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\TextUI\Configuration\Registry as ConfigurationRegistry;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_values;
use function basename;
use function bin2hex;
use function dirname;
use function end;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function Hypervel\Testbench\package_path;
use function implode;
use function is_dir;
use function is_file;
use function is_string;
use function json_encode;
use function posix_geteuid;
use function preg_match;
use function putenv;
use function random_bytes;
use function realpath;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function ucwords;

class TestCommandTest extends TestCase
{
    /** @var array<string, array{bool, null|string}> */
    private array $originalConfigurationFiles = [];

    /** @var array{bool, null|list<string>} */
    private array $originalArguments;

    protected function setUp(): void
    {
        $this->originalArguments = [
            array_key_exists('argv', $_SERVER),
            $_SERVER['argv'] ?? null,
        ];

        parent::setUp();

        foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist', 'custom-phpunit.xml'] as $file) {
            $path = $this->app->basePath($file);
            $this->originalConfigurationFiles[$path] = [
                is_file($path),
                is_file($path) ? (string) file_get_contents($path) : null,
            ];
        }
    }

    protected function tearDown(): void
    {
        $exception = null;

        try {
            $profileFiles = glob($this->app->basePath('.hypervel-phpunit-profile-*.xml')) ?: [];
        } catch (Throwable $throwable) {
            $exception = $throwable;
            $profileFiles = [];
        }

        foreach ($profileFiles as $path) {
            try {
                unlink($path);
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }
        }

        foreach ($this->originalConfigurationFiles as $path => [$existed, $contents]) {
            try {
                if ($existed) {
                    file_put_contents($path, $contents);
                } elseif (is_file($path)) {
                    unlink($path);
                }
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }
        }

        if ($this->originalArguments[0]) {
            $_SERVER['argv'] = $this->originalArguments[1];
        } else {
            unset($_SERVER['argv']);
        }

        try {
            parent::tearDown();
        } catch (Throwable $throwable) {
            $exception ??= $throwable;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    #[Test]
    #[DataProvider('profileConfigurationFiles')]
    public function itInjectsTheProfileExtensionIntoATemporaryConfigurationFile(string $file): void
    {
        $this->writePhpunitConfiguration(file: $file);

        $command = new TestCommandHarness(['profile' => true]);
        $command->setHypervel($this->app);

        $arguments = $command->phpunitArgumentsPublic([]);

        $configurationArgument = $this->firstConfigurationArgument($arguments);
        $configurationFile = substr($configurationArgument, strlen('--configuration='));

        $this->assertNotSame($this->app->basePath($file), $configurationFile);
        $this->assertSame(dirname($this->app->basePath($file)), dirname($configurationFile));
        $this->assertFileExists($configurationFile);
        $this->assertStringContainsString(ProfileExtension::class, (string) file_get_contents($configurationFile));

        $command->cleanupTemporaryConfigurationFilePublic();

        $this->assertFileDoesNotExist($configurationFile);

        $nextArguments = $command->phpunitArgumentsPublic([]);
        $nextConfigurationArgument = $this->firstConfigurationArgument($nextArguments);
        $nextConfigurationFile = substr($nextConfigurationArgument, strlen('--configuration='));

        $this->assertNotSame($configurationFile, $nextConfigurationFile);
        $this->assertFileExists($nextConfigurationFile);
    }

    /**
     * Provide configuration filenames for profiling.
     */
    public static function profileConfigurationFiles(): array
    {
        return [['phpunit.xml'], ['phpunit.dist.xml']];
    }

    #[Test]
    public function itRunsProfiledTestsWithRelativeConfigurationPaths(): void
    {
        $basePath = $this->createProfileProject();
        $_SERVER['argv'] = ['artisan', 'test', '--profile'];

        $command = new TestCommandHarness(basePath: $basePath);
        $command->setHypervel($this->app);
        $tester = new CommandTester($command);

        try {
            $exitCode = $tester->execute(['--profile' => true, '--without-tty' => true]);
            $display = $tester->getDisplay();

            $this->assertSame(0, $exitCode, $display);
            $this->assertStringContainsString('Top 10 slowest tests', $display);
            $this->assertStringContainsString('ProfileExampleTest', $display);
            $this->assertSame(1, preg_match(
                '/ProfileExampleTest.*?([0-9]+\.[0-9]{3})s/',
                $display,
                $matches,
            ));
            $this->assertGreaterThanOrEqual(0.05, (float) $matches[1]);
        } finally {
            $this->removeDirectory($basePath);
        }
    }

    #[Test]
    public function itShowsNativePhpunitOutputForSequentialTests(): void
    {
        $basePath = $this->createProfileProject();
        $_SERVER['argv'] = ['artisan', 'test'];

        $command = new TestCommandHarness(basePath: $basePath);
        $command->setHypervel($this->app);
        $tester = new CommandTester($command);

        try {
            $exitCode = $tester->execute(['--without-tty' => true]);
            $display = $tester->getDisplay();

            $this->assertSame(0, $exitCode, $display);
            $this->assertStringContainsString('OK (1 test', $display);
            $this->assertStringContainsString('1 assertion', $display);
        } finally {
            $this->removeDirectory($basePath);
        }
    }

    #[Test]
    public function itBuildsCompleteApplicationTestBinaryPaths(): void
    {
        $phpunitCommand = new TestCommandHarness;
        $paratestCommand = new TestCommandHarness(['parallel' => true]);

        foreach ([$phpunitCommand, $paratestCommand] as $command) {
            $command->setHypervel($this->app);
        }

        $this->assertSame(
            [PHP_BINARY, $this->app->basePath('vendor/phpunit/phpunit/phpunit')],
            $phpunitCommand->binaryPublic(),
        );
        $this->assertSame(
            [PHP_BINARY, $this->app->basePath('vendor/brianium/paratest/bin/paratest')],
            $paratestCommand->binaryPublic(),
        );
    }

    #[Test]
    public function itFindsThePackageConfigurationAndRunnersOutsideTheRuntime(): void
    {
        $root = ParallelTesting::tempDir('TestCommandPackage');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($root));
        $files->ensureDirectoryExists($root . '/dependencies/composer');
        $files->put($root . '/phpunit.xml.dist', '<phpunit/>');
        $files->put($root . '/dependencies/composer/installed.php', "<?php return ['root' => ['install_path' => __DIR__ . '/../../']];");
        $loader = new ClassLoader($root . '/dependencies');
        $loader->register();
        $this->beforeApplicationDestroyed($loader->unregister(...));
        $package = new Application($this->app->basePath());
        Application::setInstance($this->app);
        $package->usePackageRoot($root, refreshPackages: false);

        foreach (['phpunit/phpunit/phpunit', 'brianium/paratest/bin/paratest'] as $index => $runner) {
            $command = new TestCommandHarness(['parallel' => $index === 1]);
            $command->setHypervel($package);

            $this->assertSame($root . '/phpunit.xml.dist', $command->phpUnitConfigurationFile());
            $this->assertSame([PHP_BINARY, "{$root}/dependencies/{$runner}"], $command->binaryPublic());
        }
    }

    #[Test]
    public function itDoesNotRewriteAConfigurationThatAlreadyRegistersTheProfileExtension(): void
    {
        $this->writePhpunitConfiguration(
            '<extensions><bootstrap class="' . ProfileExtension::class . '"/></extensions>'
        );

        $command = new TestCommandHarness(['profile' => true]);
        $command->setHypervel($this->app);

        $this->assertSame($this->app->basePath('phpunit.xml'), $command->phpUnitConfigurationFilePublic());
    }

    #[Test]
    public function itBuildsParatestArgumentsAndEnvironmentVariablesForApplicationTests(): void
    {
        $this->writePhpunitConfiguration();

        $command = new TestCommandHarness([
            'parallel' => true,
            'recreate-databases' => true,
            'drop-databases' => true,
            'without-databases' => true,
            'without-cache' => true,
            'profile' => true,
        ]);
        $command->setHypervel($this->app);

        $arguments = $command->paratestArgumentsPublic([
            '--parallel',
            '--drop-databases',
            '--without-cache',
            '--profile',
            '--env=ci',
            '--filter=Example',
        ]);
        $variables = $command->paratestEnvironmentVariablesPublic();

        $this->assertContains('--runner=' . ParallelRunner::class, $arguments);
        $this->assertContains('--filter=Example', $arguments);
        $this->assertNotContains('--profile', $arguments);
        $this->assertNotContains('--env=ci', $arguments);
        $this->assertSame(1, $variables['HYPERVEL_PARALLEL_TESTING']);
        $this->assertSame($this->app->projectPath(), $variables['HYPERVEL_PARALLEL_TESTING_PROJECT_PATH']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_RECREATE_DATABASES']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_DROP_DATABASES']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE']);
        $this->assertSame('1', $variables[TestCommand::PROFILE_ENV]);
        $this->assertIsString($variables[TestCommand::PROFILE_DIRECTORY_ENV]);
    }

    #[Test]
    public function itFiltersParallelOnlyOptionsFromPhpunitArguments(): void
    {
        $this->writePhpunitConfiguration();

        $command = new TestCommandHarness;
        $command->setHypervel($this->app);

        $arguments = $command->phpunitArgumentsPublic([
            '--parallel',
            '--drop-databases',
            '--without-cache',
            '--filter=Example',
        ]);

        $this->assertContains('--filter=Example', $arguments);
        $this->assertNotContains('--parallel', $arguments);
        $this->assertNotContains('--drop-databases', $arguments);
        $this->assertNotContains('--without-cache', $arguments);
    }

    #[Test]
    public function itUsesTheRequestedEnvironmentForChildProcesses(): void
    {
        $this->writePhpunitConfiguration();

        $command = new TestCommandHarness(['env' => 'ci']);
        $command->setHypervel($this->app);

        $phpunitArguments = $command->phpunitArgumentsPublic(['--env=ci', '--filter=Example']);
        $paratestArguments = $command->paratestArgumentsPublic(['--env=ci', '--filter=Example']);

        $this->assertSame('ci', $command->phpunitEnvironmentVariablesPublic()['APP_ENV']);
        $this->assertSame('ci', $command->paratestEnvironmentVariablesPublic()['APP_ENV']);
        $this->assertContains('--filter=Example', $phpunitArguments);
        $this->assertContains('--filter=Example', $paratestArguments);
        $this->assertNotContains('--env=ci', $phpunitArguments);
        $this->assertNotContains('--env=ci', $paratestArguments);
    }

    #[Test]
    public function itClearsConfiguredEnvironmentVariablesFromEveryEnvironmentStore(): void
    {
        $basePath = ParallelTesting::tempDir('TestCommandEnvironment');
        $environmentFile = '.env.command-clear';
        $keys = [
            'HYPERVEL_TEST_COMMAND_CLEAR_ONE',
            'HYPERVEL_TEST_COMMAND_CLEAR_TWO',
        ];

        $this->removeDirectory($basePath);
        mkdir($basePath, 0700, true);
        file_put_contents($basePath . DIRECTORY_SEPARATOR . $environmentFile, implode("\n", [
            'HYPERVEL_TEST_COMMAND_CLEAR_ONE=one',
            'HYPERVEL_TEST_COMMAND_CLEAR_TWO=two',
        ]));

        $originalEnvironmentPath = $this->app->environmentPath();
        $originalEnvironmentFile = $this->app->environmentFile();

        foreach ($keys as $key) {
            $_SERVER[$key] = 'server';
            $_ENV[$key] = 'env';
            putenv("{$key}=process");
        }

        Env::enablePutenv();

        $command = new TestCommandHarness;
        $command->setHypervel($this->app);

        try {
            $this->app->useEnvironmentPath($basePath);
            $this->app->loadEnvironmentFrom($environmentFile);

            $explicit = new TestCommandHarness(['env' => '0']);
            $explicit->setHypervel($this->app);
            $explicit->clearEnvPublic();
            $this->assertSame('process', getenv($keys[0]));

            $command->clearEnvPublic();

            foreach ($keys as $key) {
                $this->assertArrayNotHasKey($key, $_SERVER);
                $this->assertArrayNotHasKey($key, $_ENV);
                $this->assertFalse(getenv($key));
            }
        } finally {
            if (is_string($originalEnvironmentPath)) {
                $this->app->useEnvironmentPath($originalEnvironmentPath);
            }

            $this->app->loadEnvironmentFrom($originalEnvironmentFile);

            foreach ($keys as $key) {
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
            }

            Env::flushRepository();
            $this->removeDirectory($basePath);
        }
    }

    #[Test]
    public function itParsesTheConfiguredParatestConfigurationFile(): void
    {
        file_put_contents($this->app->basePath('phpunit.xml'), <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php" cacheDirectory=".phpunit.cache">
    <testsuites>
        <testsuite name="Unit">
            <directory>tests/Unit</directory>
        </testsuite>
    </testsuites>
</phpunit>
XML);
        $this->writePhpunitConfiguration(file: 'custom-phpunit.xml');

        $command = new TestCommandHarness(['configuration' => 'custom-phpunit.xml'], commonArguments: []);
        $command->setHypervel($this->app);

        $configuration = ConfigurationRegistry::get();
        $arguments = $command->paratestArgumentsPublic(['--configuration=custom-phpunit.xml']);

        $this->assertSame($configuration, ConfigurationRegistry::get());
        $this->assertContains('--cache-directory', $arguments);
    }

    #[Test]
    #[DataProvider('configurationOptionForms')]
    public function itUsesTheSelectedConfigurationForProfilingAndParallelCache(string $commandClass, string $form): void
    {
        $configurationFile = $this->app->basePath('custom-phpunit.xml');
        file_put_contents($configurationFile, '<phpunit cacheDirectory=".custom-cache"/>');
        $configurationOptions = match ($form) {
            'short' => ['-c', $configurationFile],
            'attached' => ["-c{$configurationFile}"],
            'long' => ['--configuration', $configurationFile],
        };
        $options = ['--profile', ...$configurationOptions];

        $command = new $commandClass;
        $command->setHypervel($this->app);
        (new ConsoleApplication)->addCommand($command);
        $command->mergeApplicationDefinition();
        $command->setInput(new ArgvInput(['artisan', $command->getName(), ...$options], $command->getDefinition()));

        $profileConfiguration = $command->phpUnitConfigurationFile();
        $this->assertNotSame($configurationFile, $profileConfiguration);
        $this->assertStringContainsString(ProfileExtension::class, (string) file_get_contents($profileConfiguration));

        foreach (['phpunitArguments', 'paratestArguments'] as $method) {
            $arguments = (new ReflectionMethod($command, $method))->invoke($command, $options);

            $this->assertSame(
                ["--configuration={$profileConfiguration}"],
                array_values(array_filter($arguments, static fn (string $argument): bool => str_starts_with($argument, '--configuration'))),
            );

            foreach ($configurationOptions as $option) {
                $this->assertNotContains($option, $arguments);
            }

            if ($method === 'paratestArguments') {
                $this->assertNotContains('--cache-directory', $arguments);
            }
        }
    }

    /**
     * Provide configuration option forms for both test commands.
     */
    public static function configurationOptionForms(): array
    {
        return [
            'application short' => [TestCommand::class, 'short'],
            'application attached' => [TestCommand::class, 'attached'],
            'application long' => [TestCommand::class, 'long'],
            'package short' => [PackageTestCommand::class, 'short'],
            'package attached' => [PackageTestCommand::class, 'attached'],
            'package long' => [PackageTestCommand::class, 'long'],
        ];
    }

    #[Test]
    public function itResolvesExplicitConfigurationPathsWithoutRewritingThem(): void
    {
        $this->writePhpunitConfiguration(file: 'custom-phpunit.xml');
        $configurationFile = $this->app->basePath('custom-phpunit.xml');

        foreach ([
            './custom-phpunit.xml',
            '../' . basename($this->app->basePath()) . '/custom-phpunit.xml',
            $configurationFile,
        ] as $path) {
            $command = new TestCommandHarness(['configuration' => $path]);
            $command->setHypervel($this->app);

            $this->assertSame($configurationFile, realpath($command->phpUnitConfigurationFilePublic()));
        }
    }

    #[Test]
    public function itPreservesMissingExplicitConfigurationsForPhpunitToReject(): void
    {
        $this->writePhpunitConfiguration();
        $configurationFile = $this->app->basePath('missing-phpunit.xml');

        foreach ([false, true] as $profile) {
            $command = new TestCommandHarness(['configuration' => $configurationFile, 'profile' => $profile]);
            $command->setHypervel($this->app);

            $this->assertContains("--configuration={$configurationFile}", $command->paratestArgumentsPublic([]));
        }
    }

    #[Test]
    public function itFindsConfigurationWithinAnExplicitDirectory(): void
    {
        $directory = ParallelTesting::tempDir('TestCommandConfigurationDirectory');
        $this->removeDirectory($directory);
        mkdir($directory, 0700, true);

        try {
            file_put_contents($directory . '/phpunit.dist.xml', '<phpunit cacheDirectory=".phpunit.cache"/>');
            file_put_contents($directory . '/phpunit.xml.dist', '<phpunit/>');

            $command = new TestCommandHarness(['configuration' => $directory]);
            $command->setHypervel($this->app);

            $this->assertSame($directory . '/phpunit.dist.xml', $command->phpUnitConfigurationFilePublic());
            $this->assertNotContains('--cache-directory', $command->paratestArgumentsPublic([]));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    #[Test]
    public function itFindsDefaultConfigurationsInPhpunitOrderAndPreservesTheirCacheDirectory(): void
    {
        $files = ['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'];

        foreach ($files as $file) {
            file_put_contents($this->app->basePath($file), '<phpunit cacheDirectory=".phpunit.cache"/>');
        }

        $command = new TestCommandHarness(commonArguments: []);
        $command->setHypervel($this->app);

        foreach ($files as $file) {
            $this->assertSame($this->app->basePath($file), $command->phpUnitConfigurationFilePublic());
            $this->assertNotContains('--cache-directory', $command->paratestArgumentsPublic([]));
            unlink($this->app->basePath($file));
        }

        $this->assertSame('./', $command->phpUnitConfigurationFilePublic());
        $this->assertContains('--cache-directory', $command->paratestArgumentsPublic([]));
    }

    #[Test]
    #[DataProvider('cacheDirectoryArguments')]
    public function itPreservesAnExplicitParatestCacheDirectory(array $options): void
    {
        $this->writePhpunitConfiguration();

        $command = new TestCommandHarness(commonArguments: []);
        $command->setHypervel($this->app);

        $arguments = $command->paratestArgumentsPublic($options);

        foreach ($options as $option) {
            $this->assertContains($option, $arguments);
        }

        $this->assertNotContains(sys_get_temp_dir() . DIRECTORY_SEPARATOR . '__hypervel_test_cache_directory', $arguments);
    }

    /**
     * Provide supported cache-directory option forms.
     */
    public static function cacheDirectoryArguments(): array
    {
        return [
            'equals' => ['options' => ['--cache-directory=.phpunit.cache']],
            'separate value' => ['options' => ['--cache-directory', '.phpunit.cache']],
        ];
    }

    #[Test]
    public function itFiltersWithoutTtyFromForwardedArguments(): void
    {
        $this->writePhpunitConfiguration();

        $command = new TestCommandHarness;
        $command->setHypervel($this->app);

        $arguments = $command->phpunitArgumentsPublic(['--filter=Example', '--without-tty']);

        $this->assertContains('--filter=Example', $arguments);
        $this->assertNotContains('--without-tty', $arguments);
    }

    #[Test]
    public function itFiltersSpaceSeparatedCommandOptionValuesFromForwardedArguments(): void
    {
        $this->writePhpunitConfiguration();

        $command = new TestCommandHarness;
        $command->setHypervel($this->app);

        $arguments = $command->phpunitArgumentsPublic(['--min', '80', '--filter=Example']);

        $this->assertContains('--filter=Example', $arguments);
        $this->assertNotContains('--min', $arguments);
        $this->assertNotContains('80', $arguments);
    }

    #[Test]
    public function itRejectsAnUnpublishedTemporaryConfigurationFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Permission checks are unreliable when running as root.');
        }

        // A crashed run can leave this fixture read-only, so it never reuses a path.
        $basePath = ParallelTesting::tempDir(
            'TestCommandUnpublishedConfiguration-' . bin2hex(random_bytes(6)),
        );

        mkdir($basePath, 0700, true);
        try {
            file_put_contents($basePath . DIRECTORY_SEPARATOR . 'phpunit.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php"/>
XML);
            chmod($basePath, 0555);

            $command = new TestCommandHarness(['profile' => true], $basePath);
            $command->setHypervel($this->app);

            $command->phpUnitConfigurationFilePublic();
            $this->fail('The temporary configuration write failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith(
                "Unable to write temporary PHPUnit configuration [{$basePath}/.hypervel-phpunit-profile-",
                $exception->getMessage(),
            );
        } finally {
            chmod($basePath, 0700);
            $this->removeDirectory($basePath);
        }
    }

    #[Test]
    public function itCleansEveryOwnedResourceWhenArgumentConstructionFails(): void
    {
        $this->writePhpunitConfiguration();
        $_SERVER['argv'] = ['artisan', 'test', '--profile'];

        $command = new TestCommandFailureHarness;
        $command->phpunitArgumentsException = new RuntimeException('arguments failed');
        $command->setHypervel($this->app);

        try {
            (new CommandTester($command))->execute(['--profile' => true, '--without-tty' => true]);
            $this->fail('The argument construction exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('arguments failed', $exception->getMessage());
        }

        $this->assertCommandResourcesWereRemoved($command);
        $this->assertSame(['temporary configuration', 'profile directory'], $command->cleanupOrder);
    }

    #[Test]
    public function itCleansEveryOwnedResourceAfterANonInterruptSignal(): void
    {
        $this->writePhpunitConfiguration();
        $_SERVER['argv'] = ['artisan', 'test', '--profile'];

        $command = new TestCommandFailureHarness;
        $command->processCode = 'posix_kill(getmypid(), SIGTERM);';
        $command->setHypervel($this->app);

        try {
            (new CommandTester($command))->execute(['--profile' => true, '--without-tty' => true]);
            $this->fail('The process signal exception was not thrown.');
        } catch (Throwable $throwable) {
            $this->assertSame('The process has been signaled with signal "15".', $throwable->getMessage());
        }

        $this->assertCommandResourcesWereRemoved($command);
        $this->assertSame(['temporary configuration', 'profile directory'], $command->cleanupOrder);
    }

    #[Test]
    public function itCleansEveryOwnedResourceWhenProfileReportingFails(): void
    {
        $this->writePhpunitConfiguration();
        $_SERVER['argv'] = ['artisan', 'test', '--profile'];

        $command = new TestCommandFailureHarness;
        $command->profileReportException = new RuntimeException('report failed');
        $command->setHypervel($this->app);

        try {
            (new CommandTester($command))->execute(['--profile' => true, '--without-tty' => true]);
            $this->fail('The profile report exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('report failed', $exception->getMessage());
        }

        $this->assertCommandResourcesWereRemoved($command);
        $this->assertSame(['temporary configuration', 'profile directory'], $command->cleanupOrder);
    }

    #[Test]
    public function itPreservesTheOperationFailureWhileExhaustingCleanup(): void
    {
        $this->writePhpunitConfiguration();
        $_SERVER['argv'] = ['artisan', 'test', '--profile'];

        $command = new TestCommandFailureHarness;
        $command->allocateCoverageInBinary = true;
        $command->profileReportException = new RuntimeException('operation failed');
        $command->temporaryConfigurationCleanupException = new RuntimeException('temporary cleanup failed');
        $command->coverageCleanupException = new RuntimeException('coverage cleanup failed');
        $command->profileCleanupException = new RuntimeException('profile cleanup failed');
        $command->setHypervel($this->app);

        try {
            (new CommandTester($command))->execute(['--profile' => true, '--without-tty' => true]);
            $this->fail('The operation exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('operation failed', $exception->getMessage());
        }

        $this->assertCommandResourcesWereRemoved($command);
        $this->assertSame(
            ['temporary configuration', 'coverage', 'profile directory'],
            $command->cleanupOrder,
        );
    }

    #[Test]
    public function itThrowsTheFirstCleanupFailureAndStillRunsLaterCleanup(): void
    {
        $this->writePhpunitConfiguration();
        $_SERVER['argv'] = ['artisan', 'test', '--profile'];

        $command = new TestCommandFailureHarness;
        $command->allocateCoverageInBinary = true;
        $command->temporaryConfigurationCleanupException = new RuntimeException('temporary cleanup failed');
        $command->coverageCleanupException = new RuntimeException('coverage cleanup failed');
        $command->profileCleanupException = new RuntimeException('profile cleanup failed');
        $command->setHypervel($this->app);

        try {
            (new CommandTester($command))->execute(['--profile' => true, '--without-tty' => true]);
            $this->fail('The cleanup exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('temporary cleanup failed', $exception->getMessage());
        }

        $this->assertCommandResourcesWereRemoved($command);
        $this->assertSame(
            ['temporary configuration', 'coverage', 'profile directory'],
            $command->cleanupOrder,
        );
    }

    /**
     * Assert that every command-owned filesystem resource was removed.
     */
    protected function assertCommandResourcesWereRemoved(TestCommandFailureHarness $command): void
    {
        $this->assertNotNull($command->createdTemporaryConfigurationFile);
        $this->assertFileDoesNotExist($command->createdTemporaryConfigurationFile);
        $this->assertNotNull($command->createdProfileDirectory);
        $this->assertDirectoryDoesNotExist($command->createdProfileDirectory);

        if ($command->coverageReporter !== null) {
            $this->assertFileDoesNotExist($command->coverageReporter->path());
        }
    }

    /**
     * Write a PHPUnit configuration file into the disposable testbench app.
     */
    protected function writePhpunitConfiguration(string $extensions = '', string $file = 'phpunit.xml'): void
    {
        file_put_contents($this->app->basePath($file), <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php">
    {$extensions}
    <testsuites>
        <testsuite name="Unit">
            <directory>tests/Unit</directory>
        </testsuite>
    </testsuites>
</phpunit>
XML);
    }

    /**
     * Get the configuration argument from a command argument list.
     *
     * @param array<int, string> $arguments
     */
    protected function firstConfigurationArgument(array $arguments): string
    {
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--configuration=')) {
                return $argument;
            }
        }

        $this->fail('No configuration argument was found.');
    }

    /**
     * Create a tiny PHPUnit project with relative configuration paths.
     */
    protected function createProfileProject(): string
    {
        $basePath = ParallelTesting::tempDir('TestCommandProfileProject');

        $this->removeDirectory($basePath);
        mkdir($basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'Feature', 0700, true);
        symlink(package_path('vendor'), $basePath . DIRECTORY_SEPARATOR . 'vendor');

        file_put_contents($basePath . DIRECTORY_SEPARATOR . 'phpunit.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php">
    <testsuites>
        <testsuite name="Feature">
            <directory>tests/Feature</directory>
        </testsuite>
    </testsuites>
</phpunit>
XML);

        file_put_contents(
            $basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'Feature' . DIRECTORY_SEPARATOR . 'ProfileExampleTest.php',
            <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Tests\TestCase;

final class ProfileExampleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        usleep(60000);
    }

    public function test_profile_runs(): void
    {
        $this->assertTrue(true);
    }
}
PHP
        );

        return $basePath;
    }

    #[Test]
    public function itAppendsModuleTestsPathAndStripsModuleOptionsForPhpunitAndParatest(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'billing', 'reports']));
        $expectedPath = ModuleFixtures::path('blog', 'tests');

        foreach ([
            ['--module=blog', '--filter=PostTest'],
            ['--filter=PostTest', '--module=blog'],
            ['--module', 'blog', '--filter=PostTest'],
            ['--filter=PostTest', '--module', 'blog'],
            ['-M', 'blog', '--filter=PostTest'],
            ['--filter=PostTest', '-M', 'blog'],
            ['-Mblog', '--filter=PostTest'],
            ['--filter=PostTest', '-Mblog'],
            ['--module=blog', '--without-unrelated-modules', '--filter=PostTest'],
            ['--filter=PostTest', '--module=blog', '--without-unrelated-modules'],
        ] as $rawArguments) {
            $command = $this->makeBoundTestCommand($rawArguments);

            $phpunitArguments = $command->phpunitArgumentsPublic($rawArguments);
            $this->assertSame($expectedPath, end($phpunitArguments));
            $this->assertContains('--filter=PostTest', $phpunitArguments);
            $this->assertNotContains('--module=blog', $phpunitArguments);
            $this->assertNotContains('--module', $phpunitArguments);
            $this->assertNotContains('blog', $phpunitArguments);
            $this->assertNotContains('-M', $phpunitArguments);
            $this->assertNotContains('-Mblog', $phpunitArguments);
            $this->assertNotContains('--without-unrelated-modules', $phpunitArguments);

            $paratestArguments = $command->paratestArgumentsPublic($rawArguments);
            $this->assertSame($expectedPath, end($paratestArguments));
            $this->assertContains('--filter=PostTest', $paratestArguments);
            $this->assertNotContains('--module=blog', $paratestArguments);
            $this->assertNotContains('-Mblog', $paratestArguments);
            $this->assertNotContains('--without-unrelated-modules', $paratestArguments);
        }

        // Package test command does not expose application module options.
        $packageDefinition = (new PackageTestCommand)->getDefinition();
        $this->assertFalse($packageDefinition->hasOption('module'));
        $this->assertFalse($packageDefinition->hasOption('without-unrelated-modules'));
    }

    #[Test]
    public function itSetsModulesDisabledToExcludeSelectedModuleItsRequiresDevRequiresAndTheirDependencies(): void
    {
        $files = new Filesystem;
        $basePath = ParallelTesting::tempDir('TestCommandIsolatedModules');
        $files->deleteDirectory($basePath);
        $files->ensureDirectoryExists("{$basePath}/vendor/composer");
        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($basePath));

        $definitions = [
            'core' => ['requires' => [], 'devRequires' => []],
            'blog' => ['requires' => ['modules/core' => '*'], 'devRequires' => []],
            'test-base' => ['requires' => [], 'devRequires' => []],
            'test-helpers' => ['requires' => ['modules/test-base' => '*'], 'devRequires' => []],
            'billing' => ['requires' => ['modules/blog' => '*'], 'devRequires' => ['modules/test-helpers' => '*']],
            'reports' => ['requires' => [], 'devRequires' => []],
            'analytics' => ['requires' => [], 'devRequires' => []],
        ];

        $manifest = [];

        foreach ($definitions as $name => $deps) {
            $files->ensureDirectoryExists("{$basePath}/modules/{$name}");
            $studly = str_replace(' ', '', ucwords(str_replace('-', ' ', $name)));
            $package = [
                'name' => "modules/{$name}",
                'type' => Module::PACKAGE_TYPE,
                'version' => '1.0.0',
                'require' => $deps['requires'],
                'require-dev' => $deps['devRequires'],
                'autoload' => ['psr-4' => ["Modules\\{$studly}\\" => 'src/']],
                'install-path' => "../../modules/{$name}",
                'dist' => ['type' => 'path'],
            ];
            $files->put("{$basePath}/modules/{$name}/composer.json", json_encode($package, JSON_THROW_ON_ERROR));
            $manifest["modules/{$name}"] = [
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata($package),
            ];
        }

        $this->app->instance(ModuleRegistry::class, new ModuleRegistry($manifest, "{$basePath}/vendor"));

        $command = $this->makeBoundTestCommand(['--module=billing', '--without-unrelated-modules']);
        $variables = $command->phpunitEnvironmentVariablesPublic();

        $this->assertSame('analytics,reports', $variables['MODULES_DISABLED']);

        // Options placed after unknown PHPUnit flags still bind for both module and base options.
        $reorderedCommand = $this->makeBoundTestCommand([
            '--filter=InvoiceTest',
            '--module=billing',
            '--without-unrelated-modules',
            '--parallel',
            '--min=80',
            '--no-ansi',
        ]);
        $this->assertTrue($reorderedCommand->option('parallel'));
        $this->assertSame('80', $reorderedCommand->option('min'));
        $this->assertTrue($reorderedCommand->option('no-ansi'));
        $this->assertContains('--colors=never', $reorderedCommand->phpunitArgumentsPublic([
            '--filter=InvoiceTest',
            '--module=billing',
            '--without-unrelated-modules',
            '--parallel',
            '--min=80',
            '--no-ansi',
        ]));
        $this->assertSame('analytics,reports', $reorderedCommand->phpunitEnvironmentVariablesPublic()['MODULES_DISABLED']);

        // Without --without-unrelated-modules, MODULES_DISABLED is not injected.
        $plainCommand = $this->makeBoundTestCommand(['--module=billing']);
        $this->assertArrayNotHasKey('MODULES_DISABLED', $plainCommand->phpunitEnvironmentVariablesPublic());

        // Negatable flags follow the last occurrence, even around unknown PHPUnit flags.
        foreach ([['--ansi', '--no-ansi'], ['--ansi', '--filter=InvoiceTest', '--no-ansi']] as $colorArguments) {
            $colorCommand = $this->makeBoundTestCommand($colorArguments);
            $this->assertFalse($colorCommand->option('ansi'));
            $this->assertTrue($colorCommand->option('no-ansi'));
            $this->assertContains('--colors=never', $colorCommand->phpunitArgumentsPublic($colorArguments));
            $this->assertNotContains('--colors=always', $colorCommand->phpunitArgumentsPublic($colorArguments));
        }
    }

    #[Test]
    public function itFailsWhenWithoutUnrelatedModulesIsUsedWithoutModule(): void
    {
        $command = new TestCommand;
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--without-unrelated-modules' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--module', $tester->getDisplay());
    }

    #[Test]
    #[DataProvider('cachedBootstrapFiles')]
    public function itFailsWhenWithoutUnrelatedModulesIsUsedWithCachedBootstrapFiles(
        string $pathMethod,
        string $expectedMessage,
        string $expectedClearCommand,
    ): void {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));
        $cachedPath = $this->app->{$pathMethod}();
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($cachedPath));
        $files->put($cachedPath, "<?php return [];\n");

        try {
            $command = new TestCommand;
            $command->setHypervel($this->app);
            $application = new ConsoleApplication;
            $application->addCommand($command);

            $tester = new CommandTester($command);
            $exitCode = $tester->execute([
                '--module' => 'blog',
                '--without-unrelated-modules' => true,
            ]);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString($expectedMessage, $tester->getDisplay());
            $this->assertStringContainsString($expectedClearCommand, $tester->getDisplay());
        } finally {
            $files->delete($cachedPath);
        }
    }

    /**
     * Provide bootstrap cache paths that break module isolation.
     */
    public static function cachedBootstrapFiles(): array
    {
        return [
            'configuration' => ['getCachedConfigPath', 'configuration is cached', 'config:clear'],
            'routes' => ['getCachedRoutesPath', 'routes are cached', 'route:clear'],
            'events' => ['getCachedEventsPath', 'events are cached', 'event:clear'],
        ];
    }

    #[Test]
    public function itFailsWhenTargetingAVendorInstalledModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog'], vendor: ['blog']));

        $command = new TestCommand;
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        $tester = new CommandTester($command);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Module [blog] is installed as a vendor package. This command only works with the application's own modules.");

        $tester->execute(['--module' => 'blog']);
    }

    /**
     * Build a TestCommand instance with real ArgvInput bound to its definition.
     *
     * @param list<string> $arguments
     */
    protected function makeBoundTestCommand(array $arguments): BoundTestCommandHarness
    {
        $command = new BoundTestCommandHarness;
        $command->setHypervel($this->app);

        $application = new HypervelConsoleApplication($this->app, $this->app->make('events'), 'testing');
        $application->addCommand($command);

        $command->run(new ArgvInput(['artisan', 'test', ...$arguments]), new BufferedOutput);

        return $command;
    }

    /**
     * Remove a temporary directory.
     */
    protected function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file->isLink() || $file->isFile()) {
                unlink($file->getPathname());

                continue;
            }

            rmdir($file->getPathname());
        }

        rmdir($path);
    }
}

class TestCommandHarness extends TestCommand
{
    /**
     * Create a new test command harness.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(
        array $options = [],
        private readonly ?string $basePath = null,
        private readonly ?array $commonArguments = null,
    ) {
        parent::__construct();

        $definition = $this->getDefinition();
        $definition->addOptions((new ConsoleApplication)->getDefinition()->getOptions());
        $definition->addOption(new InputOption('env', null, InputOption::VALUE_OPTIONAL));
        $this->input = new ArrayInput([], $definition);
        foreach ($options as $name => $value) {
            $this->input->setOption($name, $value);
        }
    }

    /**
     * Get the common arguments for PHPUnit and ParaTest.
     *
     * @return array<int, string>
     */
    #[Override]
    protected function commonArguments(): array
    {
        return $this->commonArguments ?? parent::commonArguments();
    }

    /**
     * Get an absolute path relative to the test project root.
     */
    #[Override]
    protected function basePath(string ...$paths): string
    {
        if ($this->basePath === null) {
            return parent::basePath(...$paths);
        }

        return $this->basePath . ($paths === [] ? '' : DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $paths));
    }

    /**
     * Expose the resolved binary command.
     *
     * @return array<int, string>
     */
    public function binaryPublic(): array
    {
        return $this->binary();
    }

    /**
     * Expose the resolved PHPUnit configuration file.
     */
    public function phpUnitConfigurationFilePublic(): string
    {
        return $this->phpUnitConfigurationFile();
    }

    /**
     * Expose PHPUnit arguments.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    public function phpunitArgumentsPublic(array $options): array
    {
        return $this->phpunitArguments($options);
    }

    /**
     * Expose ParaTest arguments.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    public function paratestArgumentsPublic(array $options): array
    {
        return $this->paratestArguments($options);
    }

    /**
     * Expose PHPUnit environment variables.
     *
     * @return array<string, null|bool|int|string>
     */
    public function phpunitEnvironmentVariablesPublic(): array
    {
        return $this->phpunitEnvironmentVariables();
    }

    /**
     * Expose ParaTest environment variables.
     *
     * @return array<string, null|bool|int|string>
     */
    public function paratestEnvironmentVariablesPublic(): array
    {
        return $this->paratestEnvironmentVariables();
    }

    /**
     * Expose temporary configuration cleanup.
     */
    public function cleanupTemporaryConfigurationFilePublic(): void
    {
        $this->cleanupTemporaryConfigurationFile();
    }

    /**
     * Expose environment cleanup.
     */
    public function clearEnvPublic(): void
    {
        $this->clearEnv();
    }
}

class TestCommandFailureHarness extends TestCommandHarness
{
    public bool $allocateCoverageInBinary = false;

    public string $processCode = 'exit(0);';

    public ?Throwable $phpunitArgumentsException = null;

    public ?Throwable $profileReportException = null;

    public ?Throwable $temporaryConfigurationCleanupException = null;

    public ?Throwable $coverageCleanupException = null;

    public ?Throwable $profileCleanupException = null;

    public ?string $createdTemporaryConfigurationFile = null;

    public ?string $createdProfileDirectory = null;

    public ?TestCommandFailureCoverage $coverageReporter = null;

    /** @var list<string> */
    public array $cleanupOrder = [];

    /**
     * Get the PHP binary to execute.
     *
     * @return array<int, string>
     */
    #[Override]
    protected function binary(): array
    {
        if ($this->allocateCoverageInBinary) {
            $this->coverage();
        }

        return [PHP_BINARY, '-r', $this->processCode, '--'];
    }

    /**
     * Get the array of arguments for running PHPUnit.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    #[Override]
    protected function phpunitArguments(array $options): array
    {
        $arguments = parent::phpunitArguments($options);

        if ($this->phpunitArgumentsException !== null) {
            throw $this->phpunitArgumentsException;
        }

        return $arguments;
    }

    /**
     * Add the profile extension to a temporary PHPUnit configuration file.
     */
    #[Override]
    protected function profileConfigurationFile(string $file): string
    {
        return $this->createdTemporaryConfigurationFile = parent::profileConfigurationFile($file);
    }

    /**
     * Get the profile directory.
     */
    #[Override]
    protected function profileDirectory(): string
    {
        return $this->createdProfileDirectory = parent::profileDirectory();
    }

    /**
     * Get the coverage reporter.
     */
    #[Override]
    protected function coverage(): Coverage
    {
        return $this->coverage ??= $this->coverageReporter ??= new TestCommandFailureCoverage($this);
    }

    /**
     * Report the slowest tests.
     */
    #[Override]
    protected function reportProfile(): void
    {
        if ($this->profileReportException !== null) {
            throw $this->profileReportException;
        }
    }

    /**
     * Remove the temporary PHPUnit configuration file.
     */
    #[Override]
    protected function cleanupTemporaryConfigurationFile(): void
    {
        $this->cleanupOrder[] = 'temporary configuration';
        parent::cleanupTemporaryConfigurationFile();

        if ($this->temporaryConfigurationCleanupException !== null) {
            throw $this->temporaryConfigurationCleanupException;
        }
    }

    /**
     * Remove profile data.
     */
    #[Override]
    protected function cleanupProfileDirectory(): void
    {
        $this->cleanupOrder[] = 'profile directory';
        parent::cleanupProfileDirectory();

        if ($this->profileCleanupException !== null) {
            throw $this->profileCleanupException;
        }
    }
}

class TestCommandFailureCoverage extends Coverage
{
    /**
     * Create a coverage cleanup harness.
     */
    public function __construct(private readonly TestCommandFailureHarness $command)
    {
        parent::__construct();
    }

    /**
     * Remove temporary coverage data.
     */
    #[Override]
    public function cleanup(): void
    {
        $this->command->cleanupOrder[] = 'coverage';
        parent::cleanup();

        if ($this->command->coverageCleanupException !== null) {
            throw $this->command->coverageCleanupException;
        }
    }
}

class BoundTestCommandHarness extends TestCommand
{
    /**
     * Skip invoking PHPUnit so tests can inspect the bound input and generated arguments.
     */
    #[Override]
    public function handle(): int
    {
        return self::SUCCESS;
    }

    /**
     * Expose PHPUnit arguments using the real bound input.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    public function phpunitArgumentsPublic(array $options): array
    {
        return $this->phpunitArguments($options);
    }

    /**
     * Expose ParaTest arguments using the real bound input.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    public function paratestArgumentsPublic(array $options): array
    {
        return $this->paratestArguments($options);
    }

    /**
     * Expose PHPUnit environment variables using the real bound input.
     *
     * @return array<string, null|bool|int|string>
     */
    public function phpunitEnvironmentVariablesPublic(): array
    {
        return $this->phpunitEnvironmentVariables();
    }
}
