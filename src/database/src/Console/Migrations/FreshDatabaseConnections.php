<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_reverse;

/**
 * Keep the resolved targets of a test's fresh command across setup and teardown coroutines.
 *
 * @internal
 */
class FreshDatabaseConnections implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__database.fresh_connections';

    /**
     * @var array<array-key, array{identity: array<mixed>, dropViews: bool, dropTypes: bool}>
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
        array $names,
        bool $dropViews,
        bool $dropTypes,
    ): void {
        foreach ($names as $name) {
            $this->targets[$name] = [
                'identity' => $this->identity($database->connection($name)),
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
     * Get the names in reverse preparation order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(strval(...), array_reverse(array_keys($this->targets)));
    }

    /**
     * Check that the connection still targets the recorded database and schemas.
     */
    public function resolve(DatabaseManager $database, string $name): Connection
    {
        $connection = $database->connection($name);

        if ($this->targets[$name]['identity'] !== $this->identity($connection)) {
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
