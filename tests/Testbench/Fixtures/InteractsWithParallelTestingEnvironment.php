<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Fixtures;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;

use function array_key_exists;
use function getenv;
use function putenv;
use function touch;

trait InteractsWithParallelTestingEnvironment
{
    /**
     * The original parallel testing environment state.
     *
     * @var array<string, array{0: false|string, 1: bool, 2: mixed, 3: bool, 4: mixed}>
     */
    protected array $originalParallelEnvironment = [];

    /**
     * The previously recorded parallel testing databases.
     *
     * @var array<string, true>
     */
    protected array $originalParallelTestingDatabases = [];

    /**
     * The isolated temporary directory for the SQLite files.
     */
    protected string $temporaryDirectory = '';

    /**
     * The SQLite database file used by the tests.
     */
    protected string $databasePath = '';

    /**
     * Prepare an isolated SQLite database file and parallel testing environment.
     */
    protected function setUpParallelTestingSqliteFile(string $directoryName, string $token = '9999'): void
    {
        $this->temporaryDirectory = ParallelTesting::tempDir($directoryName);
        $files = new Filesystem;
        $files->deleteDirectory($this->temporaryDirectory);
        $files->ensureDirectoryExists($this->temporaryDirectory);
        $this->databasePath = $this->temporaryDirectory . '/database.sqlite';
        touch($this->databasePath);

        $this->originalParallelTestingDatabases = static::$parallelTestingDatabases;
        static::$parallelTestingDatabases = [];

        $this->setParallelEnvironmentVariables([
            'TEST_TOKEN' => $token,
            'HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES' => null,
        ]);
    }

    /**
     * Restore parallel testing state and remove the isolated SQLite directory.
     */
    protected function tearDownParallelTestingSqliteFile(): void
    {
        static::$parallelTestingDatabases = $this->originalParallelTestingDatabases;
        $this->restoreParallelEnvironmentVariables();

        if ($this->temporaryDirectory !== '') {
            (new Filesystem)->deleteDirectory($this->temporaryDirectory);
        }
    }

    /**
     * Override the given environment variables across all sources.
     *
     * @param array<string, null|string> $variables
     */
    protected function setParallelEnvironmentVariables(array $variables): void
    {
        $this->originalParallelEnvironment = [];

        foreach ($variables as $name => $value) {
            $this->originalParallelEnvironment[$name] = [
                getenv($name),
                array_key_exists($name, $_SERVER),
                $_SERVER[$name] ?? null,
                array_key_exists($name, $_ENV),
                $_ENV[$name] ?? null,
            ];

            if ($value === null) {
                putenv($name);
                unset($_SERVER[$name], $_ENV[$name]);
            } else {
                putenv("{$name}={$value}");
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
    }

    /**
     * Restore the captured environment variables.
     */
    protected function restoreParallelEnvironmentVariables(): void
    {
        foreach ($this->originalParallelEnvironment as $name => [$processValue, $serverExists, $serverValue, $environmentExists, $environmentValue]) {
            $processValue === false ? putenv($name) : putenv("{$name}={$processValue}");

            if ($serverExists) {
                $_SERVER[$name] = $serverValue;
            } else {
                unset($_SERVER[$name]);
            }

            if ($environmentExists) {
                $_ENV[$name] = $environmentValue;
            } else {
                unset($_ENV[$name]);
            }
        }
    }
}
