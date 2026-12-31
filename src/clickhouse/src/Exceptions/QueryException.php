<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Exceptions;

use Hypervel\Database\QueryException as BaseQueryException;
use SensitiveParameter;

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
        #[SensitiveParameter]
        array $bindings,
        ClickHouseException|ConnectionException $previous,
        #[SensitiveParameter]
        protected readonly string $rawSql,
        public readonly string $queryId,
        array $connectionDetails = [],
        ?string $readWriteType = null,
    ) {
        $this->endpoint = $previous->endpoint;

        parent::__construct($connectionName, $sql, $bindings, $previous, $connectionDetails, $readWriteType);
    }

    protected function formatConnectionDetails(): string
    {
        return parent::formatConnectionDetails() . ', Query ID: ' . $this->queryId;
    }

    /**
     * Get the SQL rendered from the operation's resolved parameter snapshot.
     */
    public function getRawSql(): string
    {
        return $this->rawSql;
    }
}
