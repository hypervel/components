<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Config;
use Hypervel\Testbench\Foundation\Console\TestCommand;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Override;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Component\Process\Process;

use function array_key_exists;
use function file_get_contents;
use function glob;
use function htmlspecialchars;
use function Hypervel\Testbench\package_path;
use function Hypervel\Testbench\parse_environment_variables;
use function is_link;
use function json_encode;
use function realpath;
use function sprintf;
use function str_replace;
use function symlink;
use function unlink;

class TestCommandTest extends TestCase
{
    #[Test]
    public function itResolvesThePhpunitConfigurationFileFromThePackageRoot(): void
    {
        $command = new TestCommandHarness;

        $this->assertSame(package_path('phpunit.xml.dist'), $command->phpUnitConfigurationFilePublic());
    }

    #[Test]
    public function itBuildsPackageRootBinaryPaths(): void
    {
        $phpunitCommand = new TestCommandHarness;
        $paratestCommand = new TestCommandHarness(['parallel' => true]);

        $this->assertSame(
            [PHP_BINARY, package_path('vendor', 'phpunit', 'phpunit', 'phpunit')],
            $phpunitCommand->binaryPublic()
        );

        $this->assertSame(
            [PHP_BINARY, package_path('vendor', 'brianium', 'paratest', 'bin', 'paratest')],
            $paratestCommand->binaryPublic()
        );
    }

    #[Test]
    public function itBuildsPhpunitArgumentsUsingThePackageConfigurationFile(): void
    {
        $command = new TestCommandHarness(['no-ansi' => true]);

        $this->assertSame(
            ['--colors=never', '--configuration=' . package_path('phpunit.xml.dist'), '--filter=Foundation'],
            $command->phpunitArgumentsPublic(['--configuration=ignored.xml', '--without-tty', '--filter=Foundation'])
        );
    }

    #[Test]
    public function itFiltersParallelOnlyOptionsFromPhpunitArgumentsForPackageTests(): void
    {
        $command = new TestCommandHarness;

        $arguments = $command->phpunitArgumentsPublic([
            '--parallel',
            '--drop-databases',
            '--without-cache',
            '--filter=Foundation',
        ]);

        $this->assertContains('--filter=Foundation', $arguments);
        $this->assertNotContains('--parallel', $arguments);
        $this->assertNotContains('--drop-databases', $arguments);
        $this->assertNotContains('--without-cache', $arguments);
    }

    #[Test]
    public function itBuildsPhpunitEnvironmentVariablesForPackageTests(): void
    {
        $command = new TestCommandHarness(['profile' => true]);
        $command->setHypervel($this->app);
        $variables = $command->phpunitEnvironmentVariablesPublic();

        $this->assertSame('testing', $variables['APP_ENV']);
        $this->assertSame('1', $variables[TestCommand::PROFILE_ENV]);
        $this->assertIsString($variables[TestCommand::PROFILE_DIRECTORY_ENV]);
        $this->assertSame('(true)', $variables['TESTBENCH_PACKAGE_TESTER']);
        $this->assertSame(package_path(), $variables['TESTBENCH_WORKING_PATH']);
        $this->assertArrayNotHasKey('TESTBENCH_APP_BASE_PATH', $variables);
    }

    #[Test]
    public function itDoesNotForwardParentRuntimeEnvironmentVariablesForPackageTests(): void
    {
        $previousParentRuntimeServerExists = array_key_exists('HYPERVEL_TEST_PARENT_RUNTIME_ENV', $_SERVER);
        $previousParentRuntimeServer = $_SERVER['HYPERVEL_TEST_PARENT_RUNTIME_ENV'] ?? null;
        $previousParentRuntimeEnvironmentExists = array_key_exists('HYPERVEL_TEST_PARENT_RUNTIME_ENV', $_ENV);
        $previousParentRuntimeEnvironment = $_ENV['HYPERVEL_TEST_PARENT_RUNTIME_ENV'] ?? null;
        $previousRedisPasswordServerExists = array_key_exists('REDIS_PASSWORD', $_SERVER);
        $previousRedisPasswordServer = $_SERVER['REDIS_PASSWORD'] ?? null;
        $previousRedisPasswordEnvironmentExists = array_key_exists('REDIS_PASSWORD', $_ENV);
        $previousRedisPasswordEnvironment = $_ENV['REDIS_PASSWORD'] ?? null;

        try {
            $_SERVER['HYPERVEL_TEST_PARENT_RUNTIME_ENV'] = 'parent';
            $_ENV['HYPERVEL_TEST_PARENT_RUNTIME_ENV'] = 'parent';
            $_SERVER['REDIS_PASSWORD'] = 'null';
            $_ENV['REDIS_PASSWORD'] = 'null';

            $command = new TestCommandHarness;
            $command->setHypervel($this->app);
            $variables = $command->phpunitEnvironmentVariablesPublic();

            $this->assertArrayNotHasKey('HYPERVEL_TEST_PARENT_RUNTIME_ENV', $variables);
            $this->assertArrayNotHasKey('REDIS_PASSWORD', $variables);
            $this->assertSame('(true)', $variables['TESTBENCH_PACKAGE_TESTER']);
        } finally {
            $this->restoreSuperglobalValue($_SERVER, 'HYPERVEL_TEST_PARENT_RUNTIME_ENV', $previousParentRuntimeServerExists, $previousParentRuntimeServer);
            $this->restoreSuperglobalValue($_ENV, 'HYPERVEL_TEST_PARENT_RUNTIME_ENV', $previousParentRuntimeEnvironmentExists, $previousParentRuntimeEnvironment);
            $this->restoreSuperglobalValue($_SERVER, 'REDIS_PASSWORD', $previousRedisPasswordServerExists, $previousRedisPasswordServer);
            $this->restoreSuperglobalValue($_ENV, 'REDIS_PASSWORD', $previousRedisPasswordEnvironmentExists, $previousRedisPasswordEnvironment);
        }
    }

    #[Test]
    public function itForwardsConfiguredEnvironmentVariablesForPackageTests(): void
    {
        $this->withTestbenchConfiguration([
            'env' => parse_environment_variables([
                'HYPERVEL_TEST_PACKAGE_ENV' => 'configured',
                'HYPERVEL_TEST_EMPTY_ENV' => '',
                'HYPERVEL_TEST_FALSE_ENV' => false,
            ]),
        ], function (): void {
            $command = new TestCommandHarness;
            $command->setHypervel($this->app);
            $variables = $command->phpunitEnvironmentVariablesPublic();

            $this->assertSame('configured', $variables['HYPERVEL_TEST_PACKAGE_ENV']);
            $this->assertSame('(empty)', $variables['HYPERVEL_TEST_EMPTY_ENV']);
            $this->assertSame('false', $variables['HYPERVEL_TEST_FALSE_ENV']);
        });
    }

    #[Test]
    public function packageCommandVariablesOverrideConfiguredEnvironmentVariables(): void
    {
        $this->withTestbenchConfiguration([
            'env' => parse_environment_variables([
                'APP_ENV' => 'local',
                'TESTBENCH_PACKAGE_TESTER' => false,
                'TESTBENCH_WORKING_PATH' => '/tmp/wrong',
            ]),
        ], function (): void {
            $command = new TestCommandHarness;
            $command->setHypervel($this->app);
            $variables = $command->phpunitEnvironmentVariablesPublic();

            $this->assertSame('testing', $variables['APP_ENV']);
            $this->assertSame('(true)', $variables['TESTBENCH_PACKAGE_TESTER']);
            $this->assertSame(package_path(), $variables['TESTBENCH_WORKING_PATH']);
            $this->assertArrayNotHasKey('TESTBENCH_APP_BASE_PATH', $variables);
        });
    }

    #[Test]
    public function itBuildsParatestArgumentsAndEnvironmentVariablesForPackageTests(): void
    {
        $command = new TestCommandHarness([
            'parallel' => true,
            'recreate-databases' => true,
            'drop-databases' => true,
            'without-databases' => true,
            'without-cache' => true,
        ]);
        $command->setHypervel($this->app);

        $arguments = $command->paratestArgumentsPublic([
            '--parallel',
            '--drop-databases',
            '--without-cache',
            '--filter=Foundation',
            '--configuration=ignored.xml',
        ]);
        $variables = $command->paratestEnvironmentVariablesPublic();

        $this->assertContains('--configuration=' . package_path('phpunit.xml.dist'), $arguments);
        $this->assertContains('--runner=Hypervel\Testbench\Features\ParallelRunner', $arguments);
        $this->assertContains('--filter=Foundation', $arguments);
        $this->assertSame(1, $variables['HYPERVEL_PARALLEL_TESTING']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_RECREATE_DATABASES']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_DROP_DATABASES']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
        $this->assertTrue($variables['HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE']);
        $this->assertSame('(true)', $variables['TESTBENCH_PACKAGE_TESTER']);
        $this->assertSame(package_path(), $variables['TESTBENCH_WORKING_PATH']);
        $this->assertArrayNotHasKey('TESTBENCH_APP_BASE_PATH', $variables);
    }

    #[Test]
    public function itAggregatesProfilesFromParallelPackageWorkers(): void
    {
        $packagePath = $this->createParallelProfilePackage();
        $vendorPath = $packagePath . DIRECTORY_SEPARATOR . 'vendor';

        try {
            $this->assertTrue(
                symlink(package_path('vendor'), $vendorPath),
                'Unable to link the fixture package dependencies.',
            );

            $process = new Process([
                PHP_BINARY,
                package_path('src/testbench/bin/testbench'),
                'package:test',
                '--parallel',
                '--profile',
                '--without-tty',
                '--processes=2',
            ], env: [
                'TESTBENCH_WORKING_PATH' => $packagePath,
            ]);
            $process->setTimeout(30);
            $process->run();
            $output = $process->getOutput() . $process->getErrorOutput();

            $this->assertSame(0, $process->getExitCode(), $output);
            $this->assertStringContainsString('Top 10 slowest tests', $output);
            $this->assertStringContainsString('ParallelProfileAlphaTest', $output);
            $this->assertStringContainsString('ParallelProfileBetaTest', $output);
            $this->assertCount(2, glob($packagePath . DIRECTORY_SEPARATOR . 'profile-worker-*') ?: []);
        } finally {
            if (is_link($vendorPath)) {
                unlink($vendorPath);
            }

            (new Filesystem)->deleteDirectory($packagePath);
        }
    }

    #[Test]
    public function itRunsPackageTestsOnACopyOfAConfiguredSkeleton(): void
    {
        $packagePath = $this->createConfiguredSkeletonPackage();
        $skeletonPath = (string) realpath($packagePath . '/skeleton');

        try {
            // PHP only fills $_ENV from the process environment when variables_order
            // includes "E", which is also when an inherited APP_BASE_PATH reaches it.
            $process = new Process([
                PHP_BINARY,
                package_path('src/testbench/bin/testbench'),
                'package:test',
                '--without-tty',
            ], env: [
                'TESTBENCH_WORKING_PATH' => $packagePath,
                'PHP_INI_SCAN_DIR' => PATH_SEPARATOR . $packagePath . '/ini',
            ]);
            $process->setTimeout(60);
            $process->run();
            $output = $process->getOutput() . $process->getErrorOutput();

            $this->assertSame(0, $process->getExitCode(), $output);

            $basePath = file_get_contents($packagePath . '/worker-base-path');

            $this->assertNotSame($skeletonPath, $basePath);
            $this->assertSame('linked', file_get_contents($packagePath . '/worker-vendor'));
            $this->assertFileDoesNotExist($skeletonPath . '/storage/configured-skeleton-probe');
        } finally {
            (new Filesystem)->deleteDirectory($packagePath);
        }
    }

    /**
     * Create a package that configures its own skeleton and records where its test runs.
     */
    private function createConfiguredSkeletonPackage(): string
    {
        $packagePath = ParallelTesting::tempDir('TestbenchConfiguredSkeletonPackage');
        $filesystem = new Filesystem;

        $filesystem->deleteDirectory($packagePath);
        $filesystem->makeDirectory($packagePath . '/tests', 0700, true);
        $filesystem->makeDirectory($packagePath . '/ini', 0700, true);
        $this->assertTrue($filesystem->copyDirectory(package_path('src/testbench/hypervel'), $packagePath . '/skeleton'));
        $this->assertTrue(symlink(package_path('vendor'), $packagePath . '/vendor'));

        $filesystem->put($packagePath . '/ini/variables-order.ini', "variables_order=EGPCS\n");
        $filesystem->put($packagePath . '/composer.json', json_encode([
            'name' => 'hypervel/tests-configured-skeleton-fixture',
        ], JSON_THROW_ON_ERROR));
        $filesystem->put($packagePath . '/testbench.yaml', "hypervel: ./skeleton\ndont-discover: []\n");
        $filesystem->put($packagePath . '/phpunit.xml', sprintf(
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php">
    <testsuites>
        <testsuite name="Skeleton">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
    <php>
        <env name="HYPERVEL_SKELETON_FIXTURE_PATH" value="%s" force="true"/>
    </php>
</phpunit>
XML,
            htmlspecialchars($packagePath, ENT_QUOTES | ENT_XML1),
        ));
        $filesystem->put($packagePath . '/tests/ConfiguredSkeletonTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ConfiguredSkeletonTest extends TestCase
{
    #[Test]
    public function recordsWhereItRuns(): void
    {
        $fixturePath = getenv('HYPERVEL_SKELETON_FIXTURE_PATH');

        file_put_contents($fixturePath . '/worker-base-path', base_path());
        file_put_contents($fixturePath . '/worker-vendor', is_link(base_path('vendor')) ? 'linked' : 'copied');

        $this->assertSame(strlen('written'), file_put_contents(base_path('storage/configured-skeleton-probe'), 'written'));
    }
}
PHP);

        return $packagePath;
    }

    /**
     * Create a tiny package whose two profile tests occupy separate workers.
     */
    private function createParallelProfilePackage(): string
    {
        $packagePath = ParallelTesting::tempDir('TestbenchParallelProfilePackage');
        $filesystem = new Filesystem;

        $filesystem->deleteDirectory($packagePath);
        $filesystem->makeDirectory($packagePath . DIRECTORY_SEPARATOR . 'tests', 0700, true);
        $filesystem->put($packagePath . DIRECTORY_SEPARATOR . 'composer.json', json_encode([
            'name' => 'hypervel/tests-parallel-profile-fixture',
        ], JSON_THROW_ON_ERROR));
        // An explicit file prevents this package from inheriting Components' Testbench configuration.
        $filesystem->put($packagePath . DIRECTORY_SEPARATOR . 'testbench.yaml', "dont-discover: []\n");
        $filesystem->put($packagePath . DIRECTORY_SEPARATOR . 'phpunit.xml', sprintf(
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php">
    <testsuites>
        <testsuite name="Profile">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
    <php>
        <env name="HYPERVEL_PROFILE_FIXTURE_PATH" value="%s" force="true"/>
    </php>
</phpunit>
XML,
            htmlspecialchars($packagePath, ENT_QUOTES | ENT_XML1),
        ));

        foreach (['Alpha', 'Beta'] as $name) {
            $filesystem->put(
                $packagePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . "ParallelProfile{$name}Test.php",
                str_replace(
                    '{{ name }}',
                    $name,
                    <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ParallelProfile{{ name }}Test extends TestCase
{
    #[Test]
    public function profileRuns(): void
    {
        usleep(100000);

        file_put_contents(
            $_SERVER['HYPERVEL_PROFILE_FIXTURE_PATH'] . '/profile-worker-' . $_SERVER['TEST_TOKEN'],
            '{{ name }}',
        );

        $this->assertTrue(true);
    }
}
PHP
                ),
            );
        }

        return $packagePath;
    }

    /**
     * Run a callback with temporary Testbench configuration.
     *
     * @param array<string, mixed> $attributes
     */
    private function withTestbenchConfiguration(array $attributes, callable $callback): void
    {
        $reflection = new ReflectionClass(Bootstrapper::class);
        $previousConfiguration = $reflection->getStaticPropertyValue('configuration');

        try {
            $reflection->setStaticPropertyValue('configuration', new Config($attributes));

            $callback();
        } finally {
            $reflection->setStaticPropertyValue('configuration', $previousConfiguration);
        }
    }

    /**
     * Restore a superglobal value.
     *
     * @param array<string, mixed> $values
     */
    private function restoreSuperglobalValue(array &$values, string $key, bool $exists, mixed $value): void
    {
        if (! $exists) {
            unset($values[$key]);

            return;
        }

        $values[$key] = $value;
    }
}

final class TestCommandHarness extends TestCommand
{
    /**
     * Create a new test command harness.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly array $options = [],
    ) {
        parent::__construct();
    }

    /**
     * Get a command option.
     */
    #[Override]
    public function option(?string $key = null): array|bool|float|int|string|null
    {
        if ($key === null) {
            return $this->options;
        }

        return $this->options[$key] ?? false;
    }

    /**
     * Expose the resolved PHPUnit configuration file.
     */
    public function phpUnitConfigurationFilePublic(): string
    {
        return $this->phpUnitConfigurationFile();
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
     * Expose Paratest arguments.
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
     * Expose Paratest environment variables.
     *
     * @return array<string, null|bool|int|string>
     */
    public function paratestEnvironmentVariablesPublic(): array
    {
        return $this->paratestEnvironmentVariables();
    }
}
