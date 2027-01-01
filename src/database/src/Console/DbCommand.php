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
use function array_key_exists;
use function array_merge;
use function is_array;

final class DbCommand extends Command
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

        try {
            $configuration ??= $this->nativeClient($connection);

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

            // The mysql version probe can fail before the client configuration exists.
            $command = $configuration->command ?? $connection['driver'];
            $this->error("{$command} not found in path.");

            return self::FAILURE;
        }

        return self::SUCCESS;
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
        $connection = $config->array('database.connections', [])[$connectionName] ?? [];

        if (! is_array($connection) || $connection === []) {
            throw new UnexpectedValueException("Invalid database connection [{$connectionName}].");
        }

        if (array_key_exists('url', $connection)) {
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
            ConnectionFactory::validateEndpoint($connection, $connectionName);
        }

        if (is_array($connection['host'] ?? null)) {
            $connection['host'] = array_first($connection['host']);
        }

        return $connection;
    }

    /**
     * @param array<string, mixed> $connection
     * @throws ProcessFailedException if the client version check fails
     * @throws UnexpectedValueException for an unsupported driver
     */
    private function nativeClient(#[SensitiveParameter] array $connection): DatabaseCliConfiguration
    {
        return match ($connection['driver']) {
            'mysql', 'mariadb' => $this->mysqlClient($connection),
            'pgsql' => new DatabaseCliConfiguration(
                'psql',
                [$connection['connect_via_database'] ?? $connection['database']],
                array_filter([
                    'PGUSER' => $connection['username'] ?? null,
                    'PGHOST' => $connection['host'] ?? null,
                    'PGPORT' => $connection['connect_via_port'] ?? $connection['port'] ?? null,
                    'PGPASSWORD' => $connection['password'] ?? null,
                ], static fn ($value) => $value !== null && $value !== '') + PostgresConnector::sslEnvironment($connection),
            ),
            'sqlite' => new DatabaseCliConfiguration('sqlite3', [$connection['database']]),
            default => throw new UnexpectedValueException(
                "Unsupported database CLI driver [{$connection['driver']}]. Register a resolver using DatabaseCliManager::extend()."
            ),
        };
    }

    /**
     * @param array<string, mixed> $connection
     */
    private function mysqlClient(#[SensitiveParameter] array $connection): DatabaseCliConfiguration
    {
        $command = $connection['driver'];
        $arguments = [];

        // Without pdo_mysql the shipped options are empty and the TLS constants are unavailable.
        if (! empty($connection['options'])) {
            $tls = MySqlClientTls::options($connection);
            if ($tls['requested']) {
                $mariaDb = $command === 'mariadb' || MySqlClientTls::isMariaDbClient(
                    $this->hypervel->make(Process::class, ['command' => [$command, '--version']])->mustRun()->getOutput()
                );
                $arguments = MySqlClientTls::arguments($tls, $mariaDb);
            }
        }

        $socket = MySqlConnector::socketPath($connection);
        if ($socket === null) {
            $arguments[] = '--host=' . $connection['host'];
            if (isset($connection['port'])) {
                $arguments[] = '--port=' . $connection['port'];
            }
        } else {
            // Override client option files that would otherwise select TCP.
            $arguments[] = '--host=localhost';
            $arguments[] = '--protocol=SOCKET';
            $arguments[] = '--socket=' . $socket;
        }

        if (($connection['username'] ?? '') !== '') {
            $arguments[] = '--user=' . $connection['username'];
        }
        if (($connection['charset'] ?? '') !== '') {
            $arguments[] = '--default-character-set=' . $connection['charset'];
        }

        $arguments[] = $connection['database'];
        $password = $connection['password'] ?? '';

        return new DatabaseCliConfiguration($command, $arguments, $password === '' ? [] : ['MYSQL_PWD' => $password]);
    }
}
