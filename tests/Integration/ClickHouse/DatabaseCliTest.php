<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Console\DbCommand;
use Hypervel\Database\DatabaseCliConfiguration;
use Hypervel\Database\DatabaseCliManager;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function htmlspecialchars;
use function is_executable;
use function json_decode;

class DatabaseCliTest extends TestCase
{
    protected string $temporaryDirectory;

    /**
     * Configure the independently selected native client endpoint.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.clickhouse.cli', [
            'command' => env('CLICKHOUSE_TEST_CLI_COMMAND', 'clickhouse-client'),
            'host' => env('CLICKHOUSE_TEST_CLI_HOST'),
            'port' => env('CLICKHOUSE_TEST_CLI_PORT'),
            'secure' => env('CLICKHOUSE_TEST_CLI_SECURE'),
            'arguments' => ['--query=SELECT currentDatabase() AS database, currentUser() AS user FORMAT JSONEachRow'],
        ]);
    }

    /**
     * Prepare a worker-isolated directory when the optional native client exists.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $command = config()->string('database.connections.clickhouse.cli.command');

        if (! is_executable($command) && (new ExecutableFinder)->find($command) === null) {
            $this->markTestSkipped('Install clickhouse-client or set CLICKHOUSE_TEST_CLI_COMMAND to run native CLI tests.');
        }

        $this->temporaryDirectory = ParallelTesting::tempDir('ClickHouseDatabaseCliTest');
        $files = $this->app->make(Filesystem::class);
        $this->beforeApplicationDestroyed(fn () => $files->deleteDirectory($this->temporaryDirectory));
        $files->deleteDirectory($this->temporaryDirectory);
        $files->ensureDirectoryExists($this->temporaryDirectory);
    }

    public function testNativeClientUsesTheCommandsSelectedDatabaseAndCredentials(): void
    {
        $selected = $this->selectedConnection();
        $configuration = $this->app->make(DatabaseCliManager::class)->resolve($selected);
        $this->assertNotNull($configuration);

        $row = $this->runClient($configuration);
        $this->assertSame($selected['database'], $row['database']);
        $this->assertSame($selected['username'], $row['user']);
    }

    public function testBundledConfigIgnoresAmbientConnectionCredentials(): void
    {
        $selected = $this->selectedConnection();
        $this->writeClientConfiguration('clickhouse-client.xml', $selected, 'hypervel_bogus_native_user', 'bogus');
        $configuration = $this->app->make(DatabaseCliManager::class)->resolve($selected);
        $this->assertNotNull($configuration);

        $row = $this->runClient($configuration);
        $this->assertSame($selected['database'], $row['database']);
        $this->assertSame($selected['username'], $row['user']);
    }

    public function testExplicitConfigRetainsNativeCredentialPrecedenceOverEnvironment(): void
    {
        $selected = $this->selectedConnection();
        $selected['cli']['config_file'] = $this->writeClientConfiguration(
            'selected.xml',
            $selected,
            $selected['username'],
            $selected['password'],
        );
        $username = $selected['username'];
        $selected['username'] = 'hypervel_bogus_native_user';
        $selected['password'] = 'bogus';
        $configuration = $this->app->make(DatabaseCliManager::class)->resolve($selected);
        $this->assertNotNull($configuration);

        $row = $this->runClient($configuration);
        $this->assertSame($selected['database'], $row['database']);
        $this->assertSame($username, $row['user']);
    }

    /**
     * Resolve the connection through the existing database command.
     */
    protected function selectedConnection(): array
    {
        $command = new DbCommand;
        $command->setHypervel($this->app);
        $input = new ArrayInput(['connection' => 'clickhouse', '--write' => true]);
        $input->bind($command->getDefinition());
        $command->setInput($input);

        return $command->getConnection($this->app->make(DatabaseCliManager::class));
    }

    /**
     * Run the resolved client without the interactive command's TTY requirement.
     */
    protected function runClient(DatabaseCliConfiguration $configuration): array
    {
        // The interactive command owns TTY setup; test its exact native client
        // configuration in batch mode so CI can capture the server's response.
        $process = new Process(
            [$configuration->command, ...$configuration->arguments],
            cwd: $this->temporaryDirectory,
            env: $configuration->environment,
            timeout: 10,
        );
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Write host-matched native credentials without exposing secrets in arguments.
     */
    protected function writeClientConfiguration(string $name, array $selected, string $username, string $password): string
    {
        $hostname = htmlspecialchars($selected['cli']['host'] ?? $selected['host'], ENT_XML1 | ENT_QUOTES);
        $username = htmlspecialchars($username, ENT_XML1 | ENT_QUOTES);
        $password = htmlspecialchars($password, ENT_XML1 | ENT_QUOTES);
        $path = $this->temporaryDirectory . '/' . $name;
        $this->app->make(Filesystem::class)->put($path, <<<XML
            <clickhouse>
                <connections_credentials>
                    <connection>
                        <name>{$hostname}</name>
                        <user>{$username}</user>
                        <password>{$password}</password>
                    </connection>
                </connections_credentials>
            </clickhouse>
            XML);

        return $path;
    }
}
