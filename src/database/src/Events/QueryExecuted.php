<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

use Hypervel\Database\Connection;
use SensitiveParameter;

class QueryExecuted
{
    /**
     * The SQL query that was executed.
     */
    public string $sql;

    /**
     * The array of query bindings.
     *
     * @var array<array-key, mixed>
     */
    public array $bindings;

    /**
     * The number of milliseconds it took to execute the query.
     */
    public ?float $time;

    /**
     * The database connection instance.
     */
    public Connection $connection;

    /**
     * The database connection name.
     */
    public ?string $connectionName;

    /**
     * The connection role used for the executed query.
     *
     * @var null|'read'|'write'
     */
    public ?string $readWriteType;

    /**
     * Whether the query was logged while the connection was pretending.
     */
    public bool $pretending;

    /**
     * The transaction level when the connection logged the query.
     */
    public readonly int $transactionLevel;

    /**
     * Create a new event instance.
     *
     * @param array<array-key, mixed> $bindings
     * @param null|'read'|'write' $readWriteType
     */
    public function __construct(
        string $sql,
        #[SensitiveParameter]
        array $bindings,
        ?float $time,
        Connection $connection,
        ?string $readWriteType = null,
        bool $pretending = false,
    ) {
        $this->sql = $sql;
        $this->time = $time;
        $this->bindings = $bindings;
        $this->connection = $connection;
        $this->transactionLevel = $connection->transactionLevel();
        $this->connectionName = $connection->getName();
        $this->readWriteType = $readWriteType;
        $this->pretending = $pretending;
    }

    /**
     * Get the raw SQL representation of the query with embedded bindings.
     */
    public function toRawSql(): string
    {
        return $this->connection
            ->query()
            ->getGrammar()
            ->substituteBindingsIntoRawSql($this->sql, $this->connection->prepareBindings($this->bindings));
    }
}
