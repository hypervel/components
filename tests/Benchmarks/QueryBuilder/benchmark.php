#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Support\Collection;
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

// The read methods run on a connection whose select() returns at once, so the builder's
// own work around a statement is timed and the database is not.
$reader = new class(static fn () => throw new LogicException('Reading must not open a database connection.'), 'benchmark') extends MySqlConnection {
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
};

$chirp = (object) ['id' => 1, 'author_id' => 5, 'text' => 'Chirp', 'likes' => 3, 'aggregate' => 5, 'exists' => 1];

$read = static fn (Closure $statement, ?Closure $build = null, ?array $rows = null, string $builder = Builder::class): Closure => static function (int $operations) use ($reader, $chirp, $statement, $build, $rows, $builder): void {
    $reader->rows = $rows ?? [$chirp];
    $query = (new $builder($reader))->from('chirps');
    $query = $build === null ? $query->where('author_id', 5)->orderByDesc('id') : $build($query);

    // A read method changes its builder, so each one gets its own copy.
    for ($index = 0; $index < $operations; ++$index) {
        $statement(clone $query);
    }
};

$builderSubclass = (new class($connection) extends Builder {})::class;

$builderWithOwnClause = new class($connection) extends Builder {
    /**
     * A clause only this builder has.
     *
     * @var null|array<int, string>
     */
    public ?array $samples = null;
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
    'read-get' => $read(static fn (Builder $query) => $query->get()),
    'read-first' => $read(static fn (Builder $query) => $query->first()),
    'read-find' => $read(static fn (Builder $query) => $query->find(1), static fn (Builder $query): Builder => $query),
    'read-value' => $read(static fn (Builder $query) => $query->value('text')),
    'read-pluck' => $read(static fn (Builder $query) => $query->pluck('text'), rows: ['Chirp']),
    'read-pluck-keyed' => $read(static fn (Builder $query) => $query->pluck('text', 'id')),
    'read-exists' => $read(static fn (Builder $query) => $query->exists()),
    'read-count' => $read(static fn (Builder $query) => $query->count()),
    'read-max' => $read(static fn (Builder $query) => $query->max('likes')),
    'read-paginate' => $read(static fn (Builder $query) => $query->paginate(50)),
    'read-simple-paginate' => $read(static fn (Builder $query) => $query->simplePaginate(50)),
    'read-cursor-paginate' => $read(static fn (Builder $query) => $query->cursorPaginate(50)),
    'read-chunk' => $read(static fn (Builder $query) => $query->chunk(100, static fn () => null)),
    'read-chunk-by-id' => $read(static fn (Builder $query) => $query->chunkById(100, static fn () => null)),
    'read-cursor' => $read(static function (Builder $query): void {
        foreach ($query->cursor() as $row);
    }),
    'read-cursor-100' => $read(static function (Builder $query): void {
        foreach ($query->cursor() as $row);
    }, rows: array_fill(0, 100, $chirp)),
    'read-cursor-100-after-query' => $read(static function (Builder $query): void {
        foreach ($query->afterQuery(static fn (Collection $rows): Collection => $rows)->cursor() as $row);
    }, rows: array_fill(0, 100, $chirp)),
    'read-get-own-builder' => $read(static fn (Builder $query) => $query->get(), builder: $builderSubclass),
    'read-count-own-builder' => $read(static fn (Builder $query) => $query->count(), builder: $builderSubclass),
    'read-pluck-aliased' => $read(static fn (Builder $query) => $query->pluck('chirps.text as body'), rows: [(object) ['body' => 'Chirp']]),
    'clone-without-own-clause' => static function (int $operations) use ($builderWithOwnClause): void {
        for ($index = 0; $index < $operations; ++$index) {
            $builderWithOwnClause->cloneWithout(['samples']);
        }
    },
]);
