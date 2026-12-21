<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\QueryBuilder\Fixtures;

use Generator;

/**
 * Makes a connection answer every statement at once, without a database.
 */
trait ReturnsAtOnce
{
    /**
     * The rows every select returns.
     *
     * @var array<int, mixed>
     */
    public array $rows = [];

    /**
     * Run a select statement against the database.
     */
    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        return $this->rows;
    }

    /**
     * Run a select statement against the database and return a generator.
     */
    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        yield from $this->rows;
    }

    /**
     * Run an insert statement against the database.
     */
    public function insert(string $query, array $bindings = [], ?string $sequence = null): bool
    {
        return true;
    }

    /**
     * Get the last insert ID.
     */
    public function getLastInsertId(?string $sequence = null): int|string
    {
        return 1;
    }

    /**
     * Execute an SQL statement and return the boolean result.
     */
    public function statement(string $query, array $bindings = []): bool
    {
        return true;
    }

    /**
     * Run an SQL statement and get the number of rows affected.
     */
    public function affectingStatement(string $query, array $bindings = []): int
    {
        return 1;
    }
}
