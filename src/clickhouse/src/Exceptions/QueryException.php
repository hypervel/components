<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Exceptions;

use Hypervel\Database\QueryException as BaseQueryException;
use Throwable;

class QueryException extends BaseQueryException
{
    public readonly string $endpoint;

    /**
     * Capture the logical operation independently of its transport's failure context.
     *
     * @param null|'read'|'write' $readWriteType
     */
    public function __construct(
        ?string $connectionName,
        string $sql,
        array $bindings,
        ClickHouseException|ConnectionException $previous,
        protected readonly string $rawSql,
        public readonly string $queryId,
        array $connectionDetails = [],
        ?string $readWriteType = null,
        bool $maskBindings = false,
    ) {
        $this->endpoint = $previous->endpoint;

        parent::__construct($connectionName, $sql, $bindings, $previous, $connectionDetails, $readWriteType, $maskBindings);
    }

    /**
     * Format the failure without converting caller-owned bindings a second time.
     */
    protected function formatMessage(
        ?string $connectionName,
        string $sql,
        array $bindings,
        Throwable $previous,
        bool $maskBindings = false,
    ): string {
        return $previous->getMessage() . ' (Connection: ' . $connectionName . $this->formatConnectionDetails()
            . ', Query ID: ' . $this->queryId . ', SQL: ' . ($maskBindings ? $sql : $this->rawSql) . ')';
    }

    /**
     * Get the SQL rendered from the operation's resolved parameter snapshot.
     */
    public function getRawSql(): string
    {
        return $this->rawSql;
    }
}
