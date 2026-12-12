#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\JoinClause;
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

$select = static fn (Closure $build): Closure => static function (int $operations) use ($connection, $build): void {
    for ($index = 0; $index < $operations; ++$index) {
        $build($connection->query())->toSql();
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

$builderSubclass = (new class($connection) extends Builder {})::class;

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
    'select-three-wheres-own-builder' => static function (int $operations) use ($connection, $builderSubclass): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new $builderSubclass($connection))
                ->from('chirps')
                ->where('author_id', 5)
                ->where('status', 'published')
                ->where('likes', '>', 3)
                ->toSql();
        }
    },
    'select-where-checked' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->where('active', true)
        ->where('deleted_at', null)),
    'select-with-bindings' => static function (int $operations) use ($connection): void {
        for ($index = 0; $index < $operations; ++$index) {
            $query = $connection->query()->from('chirps')->where('id', 1);
            $query->toSql();
            $query->getBindings();
        }
    },
    'select-where-array' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->where(['author_id' => 5, 'status' => 'published'])),
    'select-where-nested' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->where('author_id', 5)
        ->where(static fn (Builder $nested): Builder => $nested->where('status', 'draft')->orWhere('likes', '>', 10))),
    'select-where-sub' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->whereIn('author_id', static fn (Builder $sub): Builder => $sub->select('id')->from('authors')->where('active', true))),
    'select-where-json' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->where('meta->settings->language', 'en')),
    'select-aliases' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps as c')
        ->select('c.id as chirp_id', 'c.text as body')),
    'select-join' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->join('authors', 'authors.id', '=', 'chirps.author_id')
        ->select('chirps.*', 'authors.name')),
    'select-join-closure' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->leftJoin('authors', static fn (JoinClause $join): JoinClause => $join
            ->on('authors.id', '=', 'chirps.author_id')
            ->where('authors.status', 'active'))),
    'select-group-having' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->select('author_id', new Expression('count(*) as total'))
        ->groupBy('author_id')
        ->having('total', '>', 5)),
    'select-union' => $select(static fn (Builder $query): Builder => $query
        ->from('chirps')
        ->where('status', 'draft')
        ->union($query->newQuery()->from('chirps')->where('status', 'published'))
        ->orderBy('id')
        ->limit(10)),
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
