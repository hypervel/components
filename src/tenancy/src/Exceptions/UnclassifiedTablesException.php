<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use function implode;

class UnclassifiedTablesException extends TenancyException
{
    /**
     * Create an exception for unclassified database tables.
     *
     * @param list<string> $tables
     */
    public static function forTables(array $tables): self
    {
        $list = implode(', ', $tables);

        return new self("Database tables are not classified for tenancy: {$list}. Add a direct tenant_id ownership column, declare a standalone table global, or compose ownership onto the framework table.");
    }
}
