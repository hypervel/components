#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

// Building and compiling a query never asks the connection for its PDO, so no database is needed.
$connection = new MySqlConnection(
    static fn () => throw new LogicException('Compiling a query must not open a database connection.'),
    'benchmark',
);

$whereIn = static fn (int $count): Closure => static function (int $operations) use ($connection, $count): void {
    $ids = range(1, $count);

    for ($index = 0; $index < $operations; ++$index) {
        $connection->query()->from('chirps')->whereIn('id', $ids)->toSql();
    }
};

$whereIntegerInRaw = static fn (int $count): Closure => static function (int $operations) use ($connection, $count): void {
    $ids = range(1, $count);

    for ($index = 0; $index < $operations; ++$index) {
        $connection->query()->from('authors')->whereIntegerInRaw('authors.id', $ids)->toSql();
    }
};

$insert = static fn (MySqlGrammar $grammar, Expression|string $updatedAt): Closure => static function (int $operations) use ($connection, $grammar, $updatedAt): void {
    $records = array_fill(0, 100, [
        'author_id' => 5,
        'text' => 'Chirp',
        'status' => 'published',
        'likes' => 0,
        'reposts' => 0,
        'language' => 'en',
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => $updatedAt,
    ]);
    $query = $connection->query()->from('chirps');

    for ($index = 0; $index < $operations; ++$index) {
        $grammar->compileInsert($query, $records);
    }
};

$grammarWithOwnParameter = new class($connection) extends MySqlGrammar {
    /**
     * Get the appropriate query parameter place-holder for a value.
     */
    public function parameter(mixed $value): string|int|float
    {
        return parent::parameter($value);
    }
};

MicroBenchmark::run([
    'select-where-id' => static function (int $operations) use ($connection): void {
        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()->from('chirps')->where('id', 1)->toSql();
        }
    },
    'select-three-wheres' => static function (int $operations) use ($connection): void {
        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()
                ->from('chirps')
                ->where('author_id', 5)
                ->where('status', 'published')
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->limit(50)
                ->toSql();
        }
    },
    'where-in-15' => $whereIn(15),
    'where-in-100' => $whereIn(100),
    'where-in-1000' => $whereIn(1000),
    'where-integer-in-raw-15' => $whereIntegerInRaw(15),
    'where-integer-in-raw-100' => $whereIntegerInRaw(100),
    'where-integer-in-raw-1000' => $whereIntegerInRaw(1000),
    'where-integer-in-raw-nested-100' => static function (int $operations) use ($connection): void {
        $rows = array_map(static fn (int $id): array => ['id' => $id], range(1, 100));

        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()->from('authors')->whereIntegerInRaw('authors.id', $rows)->toSql();
        }
    },
    'insert-100-rows' => $insert($connection->getQueryGrammar(), '2026-01-01 00:00:00'),
    'insert-100-rows-expression' => $insert($connection->getQueryGrammar(), new Expression('now()')),
    'insert-100-rows-own-parameter' => $insert($grammarWithOwnParameter, '2026-01-01 00:00:00'),
]);
