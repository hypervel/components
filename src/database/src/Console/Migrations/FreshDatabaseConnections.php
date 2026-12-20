<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\DatabaseManager;
use RuntimeException;

use function array_keys;
use function array_replace;
use function array_reverse;
use function in_array;
use function sort;

/**
 * Keep the resolved targets of a test's fresh command across setup and teardown coroutines.
 *
 * @internal
 */
class FreshDatabaseConnections implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__database.fresh_connections';

    /**
     * @var array<string, array{string, string, list<string>, list<array<mixed>>}>
     */
    private array $targets = [];

    /**
     * Capture only the command running in this coroutine.
     *
     * @param Closure(): int $command
     */
    public function capture(Closure $command): int
    {
        $previous = CoroutineContext::get(self::CONTEXT_KEY);
        CoroutineContext::set(self::CONTEXT_KEY, $this);

        try {
            return $command();
        } finally {
            if ($previous === null) {
                CoroutineContext::forget(self::CONTEXT_KEY);
            } else {
                CoroutineContext::set(self::CONTEXT_KEY, $previous);
            }
        }
    }

    /**
     * Get the active test capture, if any.
     */
    public static function current(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }

    /**
     * Remember the databases before migrations or seeders can fail or change the configuration.
     *
     * @param list<string> $names
     */
    public function record(DatabaseManager $database, Repository $config, array $names): void
    {
        foreach ($names as $name) {
            $connection = $database->connection($name);
            $address = $this->address($connection->getConfig());
            $addresses = [$address];

            // Reconnecting can select another writer from the same configured set.
            $parsed = ConnectionName::parse($name);
            $parser = new ConfigurationUrlParser;
            $configuration = $parser->parseConfiguration($config->array("database.connections.{$parsed->base}"));
            $endpoints = $configuration[$parsed->isRead() ? 'read' : 'write'] ?? [];

            if (isset($configuration['read'], $endpoints[0])) {
                $candidates = [];
                foreach ($endpoints as $endpoint) {
                    $candidates[] = $this->address($parser->parseConfiguration(array_replace($configuration, $endpoint)));
                }

                if (in_array($address, $candidates, true)) {
                    $addresses = $candidates;
                }
            }

            $this->targets[$name] = [...$this->identity($connection), $addresses];
        }
    }

    /**
     * Identify the database and the schemas targeted by a wipe.
     *
     * @return array{string, string, list<string>}
     */
    private function identity(Connection $connection): array
    {
        $driver = $connection->getDriverName();

        return [
            $driver,
            $connection->getDatabaseName(),
            $driver === 'pgsql' ? $connection->getSchemaBuilder()->getCurrentSchemaListing() : [],
        ];
    }

    /**
     * Compare server addresses without retaining credentials or unrelated connection options.
     *
     * @param array<string, mixed> $config
     * @return array<mixed>
     */
    private function address(array $config): array
    {
        if (in_array($config['driver'], ['mysql', 'mariadb'], true) && ! empty($config['unix_socket'])) {
            return [$config['unix_socket']];
        }

        $hosts = (array) ($config['host'] ?? []);
        sort($hosts, SORT_STRING);

        return [$hosts, (string) ($config['connect_via_port'] ?? $config['port'] ?? ''), $config['connect_via_database'] ?? null];
    }

    /**
     * Get the names in reverse preparation order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_reverse(array_keys($this->targets));
    }

    /**
     * Resolve the teardown coroutine's connection without following a changed configuration.
     */
    public function resolve(DatabaseManager $database, string $name): Connection
    {
        $connection = $database->connection($name);

        [$driver, $databaseName, $schemas, $addresses] = $this->targets[$name];
        if ([$driver, $databaseName, $schemas] !== $this->identity($connection)
            || ! in_array($this->address($connection->getConfig()), $addresses, true)) {
            throw new RuntimeException("Refusing to wipe the replacement database on connection [{$name}].");
        }

        return $connection;
    }
}
