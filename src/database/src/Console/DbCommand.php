<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Connectors\MySqlConnector;
use Hypervel\Database\Connectors\PostgresConnector;
use Hypervel\Database\DatabaseCliConfiguration;
use Hypervel\Database\DatabaseCliManager;
use Hypervel\Database\MySqlClientTls;
use Hypervel\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

use function array_filter;
use function array_first;
use function array_merge;
use function array_values;
use function in_array;
use function is_array;
use function method_exists;
use function ucfirst;

class DbCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'db {connection? : The database connection that should be used}
               {--read : Connect to the read connection}
               {--write : Connect to the write connection}';

    /**
     * The console command description.
     */
    protected string $description = 'Start a new database CLI session';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $clients = $this->hypervel->make(DatabaseCliManager::class);
        try {
            $connection = $this->getConnection($clients);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $configuration = $clients->resolve($connection);
        $command = $configuration->command ?? $this->getCommand($connection);

        try {
            $configuration ??= $this->nativeClient($command, $connection);

            // Container resolution lets tests replace the process without class overloading.
            $this->hypervel->make(Process::class, [
                'command' => array_merge([$configuration->command], $configuration->arguments),
                'env' => $configuration->environment,
            ])->setTimeout(null)->setTty(true)->mustRun(function ($type, $buffer) {
                $this->output->write($buffer);
            });
        } catch (ProcessFailedException $e) {
            if ($e->getProcess()->getExitCode() !== 127) {
                throw $e;
            }

            $this->error("{$command} not found in path.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param array<string, mixed> $connection
     */
    private function nativeClient(string $command, #[SensitiveParameter] array $connection): DatabaseCliConfiguration
    {
        $arguments = $this->commandArguments($connection);
        // Without pdo_mysql the shipped options are empty and the TLS constants are unavailable.
        if (! empty($connection['options']) && in_array($connection['driver'], ['mysql', 'mariadb'], true)) {
            $tls = MySqlClientTls::options($connection);
            if ($tls['requested']) {
                $client = $this->hypervel->make(Process::class, ['command' => [$command, '--version']]);
                $mariaDb = MySqlClientTls::isMariaDbClient($client->mustRun()->getOutput());
                $arguments = array_merge(MySqlClientTls::arguments($tls, $mariaDb), $arguments);
            }
        }

        return new DatabaseCliConfiguration($command, $arguments, $this->commandEnvironment($connection) ?? []);
    }

    /**
     * Get the database connection configuration.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for invalid endpoint settings
     * @throws UnexpectedValueException
     */
    public function getConnection(DatabaseCliManager $clients): array
    {
        $config = $this->hypervel->make('config');
        $connectionName = $this->argument('connection') ?? $config->string('database.default');
        $connection = $config->array("database.connections.{$connectionName}", []);

        if (empty($connection)) {
            throw new UnexpectedValueException("Invalid database connection [{$connectionName}].");
        }

        if (! empty($connection['url'])) {
            $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);
        }

        $read = $this->option('read');
        $write = $this->option('write');
        $split = isset($connection['read']) || isset($connection['write']);

        if (($read && $write) || ($split && ! $read && ! $write)) {
            throw new UnexpectedValueException("Specify exactly one of --read or --write for database connection [{$connectionName}].");
        }

        $custom = $clients->hasResolver(ConnectionFactory::requiredDriver($connection, $connectionName));
        if ($split) {
            /** @var ConnectionFactory $factory */
            $factory = $this->hypervel->make('db.factory');
            $endpoints = $custom
                ? $factory->configuredEndpoints($factory->parseConfig($connection, $connectionName))
                : $factory->endpoints($connection, $connectionName);
            $connection = $endpoints[$read ? 'read' : 'write'][0];
        }

        if (! $custom) {
            ConnectionFactory::validateHosts($connection, $connectionName);
        }

        if (is_array($connection['host'] ?? null)) {
            $connection['host'] = array_first($connection['host']);
        }

        return $connection;
    }

    /**
     * Get the arguments for the database client command.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    public function commandArguments(#[SensitiveParameter] array $connection): array
    {
        $driver = ucfirst($connection['driver']);

        return $this->{"get{$driver}Arguments"}($connection);
    }

    /**
     * Get the environment variables for the database client command.
     *
     * @param array<string, mixed> $connection
     * @return null|array<string, scalar>
     */
    public function commandEnvironment(#[SensitiveParameter] array $connection): ?array
    {
        $driver = ucfirst($connection['driver']);

        if (method_exists($this, "get{$driver}Environment")) {
            return $this->{"get{$driver}Environment"}($connection);
        }

        return null;
    }

    /**
     * Get the database client command to run.
     *
     * @param array<string, mixed> $connection
     */
    public function getCommand(#[SensitiveParameter] array $connection): string
    {
        return match ($connection['driver']) {
            'mysql' => 'mysql',
            'mariadb' => 'mariadb',
            'pgsql' => 'psql',
            'sqlite' => 'sqlite3',
            default => throw new UnexpectedValueException(
                "Unsupported database CLI driver [{$connection['driver']}]. Register a resolver using DatabaseCliManager::extend()."
            ),
        };
    }

    /**
     * Get the arguments for the MySQL CLI.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    protected function getMysqlArguments(#[SensitiveParameter] array $connection): array
    {
        // Like the connector, a configured socket replaces the TCP host and port. The explicit host
        // and protocol keep a client option file from selecting TCP instead.
        $socket = MySqlConnector::socketPath($connection);
        $transport = $socket === null
            ? $this->getOptionalArguments([
                'host' => '--host=' . ($connection['host'] ?? ''),
                'port' => '--port=' . ($connection['port'] ?? ''),
            ], $connection)
            : ['--host=localhost', '--protocol=SOCKET', '--socket=' . $socket];

        return array_merge($transport, $this->getOptionalArguments([
            'username' => '--user=' . ($connection['username'] ?? ''),
            'charset' => '--default-character-set=' . ($connection['charset'] ?? ''),
        ], $connection), [$connection['database']]);
    }

    /**
     * Get the arguments for the MariaDB CLI.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    protected function getMariaDbArguments(#[SensitiveParameter] array $connection): array
    {
        return $this->getMysqlArguments($connection);
    }

    /**
     * Get the arguments for the Postgres CLI.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    protected function getPgsqlArguments(#[SensitiveParameter] array $connection): array
    {
        return [$connection['connect_via_database'] ?? $connection['database']];
    }

    /**
     * Get the arguments for the SQLite CLI.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    protected function getSqliteArguments(#[SensitiveParameter] array $connection): array
    {
        return [$connection['database']];
    }

    /**
     * Get the environment variables for the MySQL CLI.
     *
     * @param array<string, mixed> $connection
     * @return null|array<string, scalar>
     */
    protected function getMysqlEnvironment(#[SensitiveParameter] array $connection): ?array
    {
        return array_merge(...$this->getOptionalArguments([
            'password' => ['MYSQL_PWD' => $connection['password'] ?? ''],
        ], $connection));
    }

    /**
     * Get the environment variables for the MariaDB CLI.
     *
     * @param array<string, mixed> $connection
     * @return null|array<string, scalar>
     */
    protected function getMariaDbEnvironment(#[SensitiveParameter] array $connection): ?array
    {
        return $this->getMysqlEnvironment($connection);
    }

    /**
     * Get the environment variables for the Postgres CLI.
     *
     * @param array<string, mixed> $connection
     * @return null|array<string, scalar>
     */
    protected function getPgsqlEnvironment(#[SensitiveParameter] array $connection): ?array
    {
        $connection['port'] = $connection['connect_via_port'] ?? $connection['port'] ?? null;

        return array_merge(...$this->getOptionalArguments([
            'username' => ['PGUSER' => $connection['username'] ?? ''],
            'host' => ['PGHOST' => $connection['host'] ?? ''],
            'port' => ['PGPORT' => $connection['port'] ?? ''],
            'password' => ['PGPASSWORD' => $connection['password'] ?? ''],
        ], $connection)) + PostgresConnector::sslEnvironment($connection);
    }

    /**
     * Get the optional arguments based on the connection configuration.
     *
     * @template TValue
     *
     * @param array<string, TValue> $args
     * @param array<string, mixed> $connection
     * @return list<TValue>
     */
    protected function getOptionalArguments(#[SensitiveParameter] array $args, #[SensitiveParameter] array $connection): array
    {
        return array_values(array_filter($args, function ($key) use ($connection) {
            return isset($connection[$key]) && $connection[$key] !== '';
        }, ARRAY_FILTER_USE_KEY));
    }
}
