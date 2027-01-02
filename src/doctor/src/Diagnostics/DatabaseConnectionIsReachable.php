<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Connectors\MySqlConnector;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use PDO;
use Throwable;

use function array_values;
use function count;
use function implode;
use function is_array;
use function trim;

#[DiagnosticMetadata(group: 'database', name: 'Database connects')]
final class DatabaseConnectionIsReachable extends Diagnostic
{
    private const int CONNECTION_TIMEOUT_SECONDS = 2;

    public function __construct(
        private readonly Configured $configured,
        private readonly ConnectionFactory $factory,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'not-configured' => 'The application does not have a default database connection configured.',
            'connection-missing' => Message::make(
                summary: 'The default database connection [{connection}] is not configured.',
                remediation: 'Set DB_CONNECTION to a connection defined in config/database.php.',
            )->link(Link::docs('database', 'configuration')),
            'unreachable' => Message::make(
                summary: 'Doctor could not verify every endpoint for the default database connection [{connection}].',
                remediation: 'Check the reported endpoint, server version and connection settings.',
            )->link(Link::docs('database', 'configuration')),
            'reachable' => 'The application can connect to the default database connection.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $connection = $this->configured->string('database.default');

        if ($connection === null) {
            return $this->skip('not-configured');
        }

        $name = ConnectionName::parse($connection);
        $configuration = $this->configured->array('database.connections')[$name->base] ?? null;

        if (! is_array($configuration)) {
            // The database manager rejects an undefined default connection.
            return $this->fail('connection-missing', ['connection' => $connection]);
        }

        try {
            $failures = $this->probe($name, $configuration);

            if ($failures !== []) {
                return $this->fail('unreachable', ['connection' => $connection])
                    ->withDetails(implode(PHP_EOL, $failures));
            }
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return $this->fail('unreachable', ['connection' => $connection])
                ->withDetails($e->getMessage());
        }

        return $this->pass('reachable');
    }

    /**
     * Probe every record the selected connection can use.
     *
     * @param array<string, mixed> $configuration
     * @return list<string>
     */
    private function probe(ConnectionName $name, array $configuration): array
    {
        $failures = [];

        foreach ($this->probeConfigurations($name, $configuration) as $label => $selected) {
            try {
                $this->probeConnection($name->base, $selected);
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                $failures[] = ($label === '' ? '' : "[{$label}] ") . $exception->getMessage();
            }
        }

        return $failures;
    }

    /**
     * Select records without changing the factory's extension resolution path.
     *
     * @param array<string, mixed> $configuration
     * @return iterable<string, array<string, mixed>>
     */
    private function probeConfigurations(ConnectionName $name, array $configuration): iterable
    {
        $configuration = $this->factory->parseConfig($configuration, $name->base);
        $extension = $this->factory->getExtension($configuration, $name->base);
        $endpoints = $extension === null ? $this->factory->endpoints($configuration) : [];

        if ($extension !== null || ! $this->factory->hasReadConfig($configuration)) {
            if ($name->role !== null) {
                $configuration[Connection::READ_WRITE_TYPE_CONFIG_KEY] = $name->role;
            }

            if ($extension !== null) {
                yield '' => $configuration;
            } else {
                yield from $this->pdoProbes($configuration);
            }

            return;
        }

        foreach ($name->role !== null ? [$name->role] : [ConnectionName::WRITE, ConnectionName::READ] as $role) {
            foreach ($endpoints[$role] as $index => $selected) {
                if ($name->role !== null) {
                    $selected[Connection::READ_WRITE_TYPE_CONFIG_KEY] = $name->role;
                }

                yield from $this->pdoProbes($selected, $role . ' record ' . ($index + 1));
            }
        }
    }

    /**
     * Open and release a transient connection through its owning factory.
     *
     * @param array<string, mixed> $configuration
     */
    private function probeConnection(string $name, array $configuration): void
    {
        $database = $this->factory->make($configuration, $name);

        $failure = null;

        try {
            $database->getServerVersion();
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            try {
                $database->disconnect();
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Probe network hosts individually so failover cannot hide an unhealthy server.
     *
     * @param array<string, mixed> $configuration
     * @return iterable<string, array<string, mixed>>
     */
    private function pdoProbes(array $configuration, string $label = ''): iterable
    {
        if (is_array($configuration['options'] ?? [])) {
            $configuration['options'][PDO::ATTR_TIMEOUT] ??= self::CONNECTION_TIMEOUT_SECONDS;
        }

        $hosts = $configuration['host'] ?? null;
        $usesHosts = match ($configuration['driver'] ?? null) {
            'mysql', 'mariadb' => MySqlConnector::socketPath($configuration) === null,
            'pgsql' => true,
            default => false,
        };

        if (! $usesHosts || ! is_array($hosts) || count($hosts) < 2) {
            yield $label => $configuration;

            return;
        }

        foreach (array_values($hosts) as $index => $host) {
            $configuration['host'] = $host;

            yield trim($label . ' host ' . ($index + 1)) => $configuration;
        }
    }
}
