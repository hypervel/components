<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\DatabaseCliConfiguration;
use Hypervel\Database\DatabaseCliManager;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

use function array_filter;
use function array_key_exists;
use function array_merge;
use function array_values;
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
        $connection = $this->getConnection();
        $configuration = $this->hypervel->make(DatabaseCliManager::class)->resolve($connection);

        if ($configuration === null) {
            $command = $this->getCommand($connection);

            // MySQL sockets and PostgreSQL without a host key connect locally. An empty host list has no endpoint.
            $declaresHost = array_key_exists('host', $connection);
            $requiresHost = match ($connection['driver']) {
                'sqlite' => false,
                'mysql', 'mariadb' => empty($connection['unix_socket']) || $declaresHost,
                default => $declaresHost,
            };

            if ($requiresHost && ! isset($connection['host'])) {
                $this->components->error('No host specified for this database connection.');
                $this->newLine();

                return self::FAILURE;
            }

            $configuration = new DatabaseCliConfiguration(
                $command,
                $this->commandArguments($connection),
                $this->commandEnvironment($connection) ?? [],
            );
        }

        try {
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

            $this->error("{$configuration->command} not found in path.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Get the database connection configuration.
     *
     * @return array<string, mixed>
     *
     * @throws UnexpectedValueException
     */
    public function getConnection(): array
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

        if (isset($connection['read']) || isset($connection['write'])) {
            /** @var ConnectionFactory $factory */
            $factory = $this->hypervel->make('db.factory');
            $read = $this->option('read');
            $write = $this->option('write');

            if ($read === $write && $factory->getExtension($connection, $connectionName) === null) {
                throw new UnexpectedValueException("Specify exactly one of --read or --write for database connection [{$connectionName}].");
            }

            if ($read || $write) {
                $connection = $factory->endpoints($connection, $connectionName)[$read ? 'read' : 'write'][0];
            }
        }

        if (is_array($connection['host'] ?? null)) {
            $connection['host'] = $connection['host'][0] ?? null;
        }

        return $connection;
    }

    /**
     * Get the arguments for the database client command.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    public function commandArguments(array $connection): array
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
    public function commandEnvironment(array $connection): ?array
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
    public function getCommand(array $connection): string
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
    protected function getMysqlArguments(array $connection): array
    {
        // Like the connector, a configured socket replaces the TCP host and port. The explicit host
        // and protocol keep a client option file from selecting TCP instead.
        $transport = empty($connection['unix_socket'])
            ? $this->getOptionalArguments([
                'host' => '--host=' . ($connection['host'] ?? ''),
                'port' => '--port=' . ($connection['port'] ?? ''),
            ], $connection)
            : ['--host=localhost', '--protocol=SOCKET', '--socket=' . $connection['unix_socket']];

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
    protected function getMariaDbArguments(array $connection): array
    {
        return $this->getMysqlArguments($connection);
    }

    /**
     * Get the arguments for the Postgres CLI.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    protected function getPgsqlArguments(array $connection): array
    {
        return [$connection['database']];
    }

    /**
     * Get the arguments for the SQLite CLI.
     *
     * @param array<string, mixed> $connection
     * @return list<string>
     */
    protected function getSqliteArguments(array $connection): array
    {
        return [$connection['database']];
    }

    /**
     * Get the environment variables for the MySQL CLI.
     *
     * @param array<string, mixed> $connection
     * @return null|array<string, scalar>
     */
    protected function getMysqlEnvironment(array $connection): ?array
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
    protected function getMariaDbEnvironment(array $connection): ?array
    {
        return $this->getMysqlEnvironment($connection);
    }

    /**
     * Get the environment variables for the Postgres CLI.
     *
     * @param array<string, mixed> $connection
     * @return null|array<string, scalar>
     */
    protected function getPgsqlEnvironment(array $connection): ?array
    {
        return array_merge(...$this->getOptionalArguments([
            'username' => ['PGUSER' => $connection['username'] ?? ''],
            'host' => ['PGHOST' => $connection['host'] ?? ''],
            'port' => ['PGPORT' => $connection['port'] ?? ''],
            'password' => ['PGPASSWORD' => $connection['password'] ?? ''],
        ], $connection));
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
    protected function getOptionalArguments(array $args, array $connection): array
    {
        return array_values(array_filter($args, function ($key) use ($connection) {
            return isset($connection[$key]) && $connection[$key] !== '';
        }, ARRAY_FILTER_USE_KEY));
    }
}
