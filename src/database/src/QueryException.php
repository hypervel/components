<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Support\Facades\DB;
use PDOException;
use SensitiveParameter;
use Throwable;

use function implode;
use function is_array;
use function is_string;

class QueryException extends PDOException
{
    /**
     * The database connection name.
     */
    public ?string $connectionName;

    /**
     * The SQL for the query.
     */
    protected string $sql;

    /**
     * The bindings for the query.
     *
     * @var array<array-key, mixed>
     */
    protected array $bindings;

    /**
     * The connection role used for the executed query.
     *
     * @var null|'read'|'write'
     */
    public ?string $readWriteType;

    /**
     * The connection details for the query (host, port, database, etc.).
     *
     * @var array<string, mixed>
     */
    protected array $connectionDetails = [];

    /**
     * Create a new query exception instance.
     *
     * @param array<array-key, mixed> $bindings
     * @param array<string, mixed> $connectionDetails
     * @param null|'read'|'write' $readWriteType
     */
    public function __construct(
        ?string $connectionName,
        string $sql,
        #[SensitiveParameter]
        array $bindings,
        Throwable $previous,
        array $connectionDetails = [],
        ?string $readWriteType = null,
    ) {
        parent::__construct('', 0, $previous);

        $this->connectionName = $connectionName;
        $this->sql = $sql;
        $this->bindings = $bindings;
        $this->connectionDetails = $connectionDetails;
        $this->readWriteType = $readWriteType;
        $this->code = $previous->getCode();
        $this->message = $previous->getMessage() . ' (Connection: ' . $connectionName
            . $this->formatConnectionDetails() . ', SQL: ' . $sql . ')';

        if ($previous instanceof PDOException) {
            $this->errorInfo = $previous->errorInfo;
        }
    }

    /**
     * Format the connection details for the error message.
     */
    protected function formatConnectionDetails(): string
    {
        if (empty($this->connectionDetails)) {
            return '';
        }

        $driver = $this->connectionDetails['driver'] ?? '';

        $segments = [];

        if ($driver !== 'sqlite') {
            $socket = $this->connectionDetails['unix_socket'] ?? '';
            if (is_string($socket) && $socket !== '') {
                $segments[] = 'Socket: ' . $socket;
            } else {
                $host = $this->connectionDetails['host'] ?? '';

                $segments[] = 'Host: ' . (is_array($host) ? implode(', ', $host) : $host);
                $segments[] = 'Port: ' . ($this->connectionDetails['port'] ?? '');
            }
        }

        $segments[] = 'Database: ' . ($this->connectionDetails['database'] ?? '');

        return ', ' . implode(', ', $segments);
    }

    /**
     * Get the connection name for the query.
     */
    public function getConnectionName(): ?string
    {
        return $this->connectionName;
    }

    /**
     * Get the SQL for the query.
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Get the raw SQL representation of the query with embedded bindings.
     */
    public function getRawSql(): string
    {
        return DB::connection($this->getConnectionName())
            ->getQueryGrammar()
            ->substituteBindingsIntoRawSql($this->getSql(), $this->getBindings());
    }

    /**
     * Get the bindings for the query.
     *
     * @return array<array-key, mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * Get information about the connection such as host, port, database, etc.
     *
     * @return array<string, mixed>
     */
    public function getConnectionDetails(): array
    {
        return $this->connectionDetails;
    }
}
