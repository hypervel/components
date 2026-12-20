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
use Hypervel\Database\PdoConnection;
use RuntimeException;

use function array_all;
use function array_keys;
use function array_replace;
use function array_reverse;
use function filter_var;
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
     * @var array<string, array{identity: array<mixed>, addresses: list<array<mixed>>, dropViews: bool, dropTypes: bool}>
     */
    private array $targets = [];

    /**
     * Capture only the command running in this coroutine.
     *
     * @param Closure(): void $command
     */
    public function capture(Closure $command): void
    {
        $previous = CoroutineContext::get(self::CONTEXT_KEY);
        CoroutineContext::set(self::CONTEXT_KEY, $this);

        try {
            $command();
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
    public function record(
        DatabaseManager $database,
        Repository $config,
        array $names,
        bool $dropViews,
        bool $dropTypes,
    ): void {
        foreach ($names as $name) {
            $connection = $database->connection($name);
            $parsed = ConnectionName::parse($name);
            $addresses = $this->connectionAddresses($connection, $parsed);

            // PDO resolves a single endpoint. A reconnect may select another configured writer.
            if ($connection instanceof PdoConnection) {
                $configuration = (new ConfigurationUrlParser)->parseConfiguration(
                    $config->array("database.connections.{$parsed->base}")
                );

                if (isset($configuration['read'])) {
                    $candidates = $this->addresses($configuration, $parsed);
                    if (in_array($addresses[0], $candidates, true)) {
                        $addresses = $candidates;
                    }
                }
            }

            $this->targets[$name] = [
                'identity' => $this->identity($connection),
                'addresses' => $addresses,
                'dropViews' => $dropViews,
                'dropTypes' => $dropTypes,
            ];
        }
    }

    /**
     * Identify the database and the schemas targeted by a wipe.
     *
     * @return array<mixed>
     */
    private function identity(Connection $connection): array
    {
        $driver = $connection->getDriverName();

        return [
            $driver,
            $connection->getDatabaseName(),
            $driver === 'pgsql' ? $connection->getSchemaBuilder()->getCurrentSchemaListing() : [],
            $connection->getConfig('cluster'),
        ];
    }

    /**
     * Resolve the endpoints that can execute schema statements on this connection.
     *
     * @return list<array<mixed>>
     */
    private function connectionAddresses(Connection $connection, ConnectionName $name): array
    {
        return $connection instanceof PdoConnection
            ? [$this->address($connection->getConfig())]
            : $this->addresses((new ConfigurationUrlParser)->parseConfiguration($connection->getConfig()), $name);
    }

    /**
     * Expand single and multiple endpoint overrides, including connection URLs.
     *
     * @param array<string, mixed> $config
     * @return list<array<mixed>>
     */
    private function addresses(array $config, ConnectionName $name): array
    {
        $parser = new ConfigurationUrlParser;
        $role = $name->isRead() && ! empty($config['read']) ? 'read' : 'write';
        $endpoints = $config[$role] ?? [];
        $addresses = [];

        foreach (isset($endpoints[0]) ? $endpoints : [$endpoints] as $endpoint) {
            $addresses[] = $this->address($parser->parseConfiguration(array_replace($config, $endpoint)));
        }

        return $addresses;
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

        return [
            $hosts,
            (string) ($config['connect_via_port'] ?? $config['port'] ?? ''),
            $config['connect_via_database'] ?? null,
            filter_var($config['secure'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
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

        $target = $this->targets[$name];
        $current = $this->connectionAddresses($connection, ConnectionName::parse($name));

        if ($target['identity'] !== $this->identity($connection)
            || ! array_all($current, static fn (array $address): bool => in_array($address, $target['addresses'], true))) {
            throw new RuntimeException("Refusing to wipe the replacement database on connection [{$name}].");
        }

        return $connection;
    }

    /**
     * Wipe a database using the options of the command that refreshed it.
     */
    public function wipe(DatabaseManager $database, string $name): void
    {
        $connection = $this->resolve($database, $name);

        if ($connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }

        $schema = $connection->getSchemaBuilder();

        if ($this->targets[$name]['dropViews']) {
            $schema->dropAllViews();
        }

        $schema->dropAllTables();

        if ($this->targets[$name]['dropTypes']) {
            $schema->dropAllTypes();
        }
    }
}
