<?php

declare(strict_types=1);

namespace Hypervel\Types\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;

use function PHPStan\Testing\assertType;

/**
 * Expose native components without claiming that the schema grammar is initialized.
 */
function nativeConnectionTypes(Connection $connection, Builder $query): void
{
    assertType('Hypervel\ClickHouse\Query\Grammar', $connection->getQueryGrammar());
    assertType('Hypervel\ClickHouse\Schema\Grammar|null', $connection->getSchemaGrammar());
    assertType('Hypervel\ClickHouse\Query\Processor', $connection->getPostProcessor());
    assertType('Hypervel\ClickHouse\Schema\Builder', $connection->getSchemaBuilder());
    assertType('Hypervel\ClickHouse\Query\Builder', $connection->query());
    assertType('Hypervel\ClickHouse\Query\Builder', $connection->table('events'));
    assertType('Hypervel\ClickHouse\Connection', $query->getConnection());
    assertType('Hypervel\ClickHouse\Connection', $query->connection);
    assertType('Hypervel\ClickHouse\Query\Grammar', $query->grammar);
}
