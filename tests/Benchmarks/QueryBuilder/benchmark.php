#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Connection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Database\SessionConfigurator;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Collection;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Tests\Benchmarks\QueryBuilder\Fixtures\ReturnsAtOnce;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

// Building and compiling a query never asks the connection for its PDO, so no database is needed.
$connection = new MySqlConnection(
    static fn () => throw new LogicException('Compiling a query must not open a database connection.'),
    'benchmark',
);

$wrap = static fn (MySqlGrammar $grammar, string $column): Closure => static function (int $operations) use ($grammar, $column): void {
    for ($index = 0; $index < $operations; ++$index) {
        $grammar->wrap($column);
    }
};

$grammarWithOwnSegments = new class($connection) extends MySqlGrammar {
    /**
     * Wrap the given value segments.
     */
    protected function wrapSegments(array $segments): string
    {
        return parent::wrapSegments($segments);
    }
};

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

// The read and write methods run on connections that answer every statement at once, so
// the builder's own work around a statement is timed and the database is not.
$noDatabase = static fn () => throw new LogicException('Running a statement must not open a database connection.');

$mysql = new class($noDatabase, 'benchmark') extends MySqlConnection {
    use ReturnsAtOnce;
};

$postgres = new class($noDatabase, 'benchmark') extends PostgresConnection {
    use ReturnsAtOnce;
};

$sqlite = new class($noDatabase, 'benchmark') extends SQLiteConnection {
    use ReturnsAtOnce;
};

$chirp = (object) ['id' => 1, 'author_id' => 5, 'text' => 'Chirp', 'likes' => 3, 'aggregate' => 5, 'exists' => 1];

$read = static fn (Closure $statement, ?Closure $build = null, ?array $rows = null, string $builder = Builder::class): Closure => static function (int $operations) use ($mysql, $chirp, $statement, $build, $rows, $builder): void {
    $mysql->rows = $rows ?? [$chirp];
    $query = (new $builder($mysql))->from('chirps');
    $query = $build === null ? $query->where('author_id', 5)->orderByDesc('id') : $build($query);

    // A read method changes its builder, so each one gets its own copy.
    for ($index = 0; $index < $operations; ++$index) {
        $statement(clone $query);
    }
};

$write = static fn (Connection $connection, Closure $statement, ?Closure $build = null, string $builder = Builder::class): Closure => static function (int $operations) use ($connection, $chirp, $statement, $build, $builder): void {
    $connection->rows = [$chirp];
    $query = (new $builder($connection))->from('chirps');
    $query = $build === null ? $query->where('id', 1) : $build($query);

    for ($index = 0; $index < $operations; ++$index) {
        $statement(clone $query);
    }
};

$record = [
    'author_id' => 5,
    'text' => 'Chirp',
    'status' => 'published',
    'likes' => 0,
    'reposts' => 0,
    'language' => 'en',
    'created_at' => '2026-01-01 00:00:00',
    'updated_at' => '2026-01-01 00:00:00',
];
$records = array_fill(0, 100, $record);
$expressionRecords = array_fill(0, 100, ['updated_at' => new Expression('now()')] + $record);
$likes = $mysql->query()->from('likes')->selectRaw('count(*)')->whereColumn('likes.chirp_id', 'chirps.id');
$edit = ['text' => 'Edited', 'status' => 'draft', 'updated_at' => '2026-01-02 00:00:00'];
$jsonEdit = ['meta->lang' => 'en', 'text' => 'Edited'];
$table = static fn (Builder $query): Builder => $query;
$drafts = static fn (Builder $query): Builder => $query->where('status', 'draft')->orderBy('id')->limit(10);
$withAuthors = static fn (Builder $query): Builder => $query
    ->join('authors', 'authors.id', '=', 'chirps.author_id')
    ->where('authors.active', false);
$rawSql = static fn (Builder $query): Builder => $query->where('author_id', 5)->where('likes', '>', 3);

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

// The connection-* scenarios run real statements on in-memory SQLite, so what the connection adds on top of
// PDO is timed. Inside a coroutine Swoole runs each SQLite step on its thread pool, about 9 µs a row, which
// would bury that, so the hook is off while one of them runs.
$items = static function (): PDO {
    $pdo = new PDO('sqlite::memory:', options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ]);
    $pdo->exec('create table items (id integer primary key, name text, score integer)');

    for ($id = 1; $id <= 100; ++$id) {
        $pdo->exec("insert into items (id, name, score) values ({$id}, 'item {$id}', {$id})");
    }

    return $pdo;
};

$handles = [];

$statement = static fn (Closure $run, string $class = SQLiteConnection::class, bool $readHandle = false): Closure => static function (int $operations) use (&$handles, $items, $run, $class, $readHandle): void {
    $flags = Runtime::getHookFlags();
    Runtime::setHookFlags($flags & ~SWOOLE_HOOK_PDO_SQLITE);

    try {
        $database = new $class($handles['write'] ??= $items(), ':memory:');
        $database->setEventDispatcher(new Dispatcher(new Container));

        if ($readHandle) {
            $database->setReadPdo($handles['read'] ??= $items());
        }

        for ($index = 0; $index < $operations; ++$index) {
            $run($database);
        }
    } finally {
        Runtime::setHookFlags($flags);
    }
};

$selectItem = static fn (PdoConnection $database): array => $database->select('select * from items where id = ?', [1]);
$updateItem = static fn (PdoConnection $database): int => $database->update('update items set score = ? where id = ?', [5, 1]);
$selectIn = static function (string $column, array $values): Closure {
    $query = "select count(*) from items where {$column} in (" . implode(', ', array_fill(0, count($values), '?')) . ')';

    return static fn (PdoConnection $database): array => $database->select($query, $values);
};
$readCursor = static fn (int $rows): Closure => static function (PdoConnection $database) use ($rows): void {
    foreach ($database->cursor('select * from items where id <= ?', [$rows]) as $item);
};

$connectionWithOwnCallback = (new class($noDatabase) extends SQLiteConnection {
    /**
     * Run a SQL statement.
     */
    protected function runQueryCallback(string $query, array $bindings, Closure $callback): mixed
    {
        return parent::runQueryCallback($query, $bindings, $callback);
    }
})::class;

$sessionConfigurator = new class implements SessionConfigurator {
    /**
     * Return the complete desired state identity for the connection.
     */
    public function state(PdoConnection $connection): ?string
    {
        return 'tenant:7';
    }

    /**
     * Apply the complete desired state to the physical database session.
     */
    public function apply(PDO $pdo, string $state, PdoConnection $connection): void
    {
    }
};

MicroBenchmark::run([
    'wrap-first' => static function (int $operations) use ($connection): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new MySqlGrammar($connection))->wrap('id');
        }
    },
    'wrap-column' => $wrap($connection->getQueryGrammar(), 'id'),
    'wrap-qualified' => $wrap($connection->getQueryGrammar(), 'users.id'),
    'wrap-own-segments' => $wrap($grammarWithOwnSegments, 'id'),
    'select-ten-columns' => $select(static fn (Builder $query): Builder => $query
        ->from('posts')
        ->select(['id', 'user_id', 'slug', 'title', 'subtitle', 'description', 'content', 'created_at', 'updated_at', 'deleted_at'])
        ->where('id', 1)),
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
    'where-in-100-own-builder' => static function (int $operations) use ($connection, $builderSubclass): void {
        $ids = range(1, 100);

        for ($index = 0; $index < $operations; ++$index) {
            (new $builderSubclass($connection))->from('chirps')->whereIn('id', $ids)->toSql();
        }
    },
    'write-insert' => $write($mysql, static fn (Builder $query) => $query->insert($record), $table),
    'write-insert-100' => $write($mysql, static fn (Builder $query) => $query->insert($records), $table),
    'write-insert-100-expression' => $write(
        $mysql,
        static fn (Builder $query) => $query->insert($expressionRecords),
        $table,
    ),
    'write-insert-100-own-builder' => $write($mysql, static fn (Builder $query) => $query->insert($records), $table, $builderSubclass),
    'write-insert-get-id' => $write($mysql, static fn (Builder $query) => $query->insertGetId($record), $table),
    'write-update' => $write($mysql, static fn (Builder $query) => $query->update($edit)),
    'write-update-pgsql' => $write($postgres, static fn (Builder $query) => $query->update($edit)),
    'write-update-sqlite' => $write($sqlite, static fn (Builder $query) => $query->update($edit)),
    'write-update-json' => $write($mysql, static fn (Builder $query) => $query->update($jsonEdit)),
    'write-update-json-pgsql' => $write($postgres, static fn (Builder $query) => $query->update($jsonEdit)),
    'write-update-json-sqlite' => $write($sqlite, static fn (Builder $query) => $query->update($jsonEdit)),
    'write-update-sub' => $write($mysql, static fn (Builder $query) => $query->update(['likes' => $likes])),
    'write-update-join' => $write($mysql, static fn (Builder $query) => $query->update(['chirps.status' => 'hidden']), $withAuthors),
    'write-update-limit' => $write($mysql, static fn (Builder $query) => $query->update(['status' => 'hidden']), $drafts),
    'write-update-limit-pgsql' => $write($postgres, static fn (Builder $query) => $query->update(['status' => 'hidden']), $drafts),
    'write-update-limit-sqlite' => $write($sqlite, static fn (Builder $query) => $query->update(['status' => 'hidden']), $drafts),
    'write-update-from-pgsql' => $write($postgres, static fn (Builder $query) => $query->updateFrom(['status' => 'hidden']), $withAuthors),
    'write-increment' => $write($mysql, static fn (Builder $query) => $query->increment('likes')),
    'write-update-or-insert' => $write($mysql, static fn (Builder $query) => $query->updateOrInsert(['id' => 1], ['text' => 'Edited']), $table),
    'write-upsert' => $write($mysql, static fn (Builder $query) => $query->upsert([$record + ['id' => 1]], ['id'], ['text', 'status', 'updated_at']), $table),
    'write-upsert-pgsql' => $write($postgres, static fn (Builder $query) => $query->upsert([$record + ['id' => 1]], ['id'], ['text', 'status', 'updated_at']), $table),
    'write-upsert-sqlite' => $write($sqlite, static fn (Builder $query) => $query->upsert([$record + ['id' => 1]], ['id'], ['text', 'status', 'updated_at']), $table),
    'write-upsert-100' => $write($mysql, static fn (Builder $query) => $query->upsert($records, ['author_id', 'text'], ['status', 'updated_at']), $table),
    'write-delete' => $write($mysql, static fn (Builder $query) => $query->delete()),
    'write-delete-join' => $write($mysql, static fn (Builder $query) => $query->delete(), $withAuthors),
    'write-delete-limit' => $write($mysql, static fn (Builder $query) => $query->delete(), $drafts),
    'write-delete-limit-pgsql' => $write($postgres, static fn (Builder $query) => $query->delete(), $drafts),
    'write-delete-limit-sqlite' => $write($sqlite, static fn (Builder $query) => $query->delete(), $drafts),
    'raw-sql' => $write($mysql, static fn (Builder $query) => $query->toRawSql(), $rawSql),
    'raw-sql-pgsql' => $write($postgres, static fn (Builder $query) => $query->toRawSql(), $rawSql),
    'raw-sql-where-in-100' => $write($mysql, static fn (Builder $query) => $query->toRawSql(), static fn (Builder $query): Builder => $query->whereIn('id', range(1, 100))),
    'select-where-json-pgsql' => $write($postgres, static fn (Builder $query) => $query->toSql(), static fn (Builder $query): Builder => $query->where('meta->settings->language', 'en')),
    'select-full-text-pgsql' => $write($postgres, static fn (Builder $query) => $query->toSql(), static fn (Builder $query): Builder => $query->whereFullText(['title', 'body'], 'swoole')),
    'connection-select' => $statement($selectItem),
    'connection-select-read-handle' => $statement($selectItem, readHandle: true),
    'connection-select-own-connection' => $statement($selectItem, $connectionWithOwnCallback),
    'connection-select-session-configurator' => static function (int $operations) use ($statement, $selectItem, $sessionConfigurator): void {
        PdoConnection::configureSessionUsing($sessionConfigurator);

        try {
            $statement($selectItem)($operations);
        } finally {
            PdoConnection::flushState();
        }
    },
    'connection-select-in-100' => $statement($selectIn('id', range(1, 100))),
    'connection-select-in-100-strings' => $statement($selectIn('name', array_map(static fn (int $id): string => "item {$id}", range(1, 100)))),
    'connection-select-in-100-nulls' => $statement($selectIn('id', array_fill(0, 100, null))),
    'connection-update' => $statement($updateItem),
    'connection-update-own-connection' => $statement($updateItem, $connectionWithOwnCallback),
    'connection-insert' => $statement(static fn (PdoConnection $database): bool => $database->insert(
        'insert or replace into items (id, name, score) values (?, ?, ?)',
        [101, 'item 101', 101],
    )),
    'connection-cursor' => $statement($readCursor(1)),
    'connection-cursor-100' => $statement($readCursor(100)),
]);
