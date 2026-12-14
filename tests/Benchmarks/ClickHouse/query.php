#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Eloquent\Builder as EloquentBuilder;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Support\Collection;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$compiler = new RequestCompiler(new SqlLexer, new BinaryJsonEncoder);
$connection = new class(['database' => 'analytics', 'name' => 'analytics'], null, $compiler, new BinaryJsonDecoder, new ValueDecoder) extends Connection {
    public Result $response;

    /**
     * Return the buffered response without compiling parameters or contacting a server.
     */
    public function selectResult(string $sql, array $bindings = [], bool $useReadPdo = true, ?QueryOptions $options = null): Result
    {
        return $this->response;
    }
};

$connection->response = new Result(new Collection([(object) ['id' => 1, 'tenant_id' => 2]]), [], 'read');
$model = new class extends Model {
    protected ?string $table = 'events';

    protected UnitEnum|string|null $connection = 'analytics';
};
$events = (new EloquentBuilder($connection->query()))->setModel($model);
$columns = ['id', 'tenant_id'];

$compile = static fn (string $sql, array $bindings): Closure => static function (int $operations) use ($compiler, $sql, $bindings): void {
    for ($index = 0; $index < $operations; ++$index) {
        $compiler->compile($sql, $bindings);
    }
};

$sql = $connection->query()->from('events')->select($columns)->where('tenant_id', 2)->toSql();
$ids = range(1, 100);

MicroBenchmark::run([
    'options' => static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            QueryOptions::make();
        }
    },
    'result' => static function (int $operations) use ($connection, $columns): void {
        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()->from('events')->where('tenant_id', 2)->result($columns);
        }
    },
    'result-callbacks' => static function (int $operations) use ($connection, $columns): void {
        $before = static fn (Builder $query) => $query->queryId('read')->useWritePdo();
        $after = static fn (Collection $rows) => $rows->reverse();

        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()->from('events')->where('tenant_id', 2)->beforeQuery($before)->afterQuery($after)->result($columns);
        }
    },
    'result-page' => static function (int $operations) use ($connection, $columns): void {
        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()->from('events')->where('tenant_id', 2)->forPageAfterId(10, 1)->result($columns);
        }
    },
    'result-fill' => static function (int $operations) use ($connection): void {
        for ($index = 0; $index < $operations; ++$index) {
            $connection->query()->from('events')->orderByWithFill('id', from: 1, to: 20)->forPageAfterId(10, 1)->result();
        }
    },
    'eloquent-result' => static function (int $operations) use ($events): void {
        for ($index = 0; $index < $operations; ++$index) {
            $events->result();
        }
    },
    'compile-count' => $compile('select count(*) from events', []),
    'compile-tenant' => $compile($sql, [2]),
    'compile-page' => $compile($sql . ' and id > ? order by id asc limit 50', [2, 1]),
    'compile-list' => $compile($sql . ' and id in (' . implode(', ', array_fill(0, count($ids), '?')) . ')', [2, ...$ids]),
    'compile-array' => $compile('select ?', [$ids]),
    'compile-typed' => $compile('select {ids:Array(UInt64)}', ['ids' => $ids]),
    'compile-comment' => $compile($sql . ' /* tenant */', [2]),
    'compile-mixed' => $compile('select ?, {p0:UInt64}, {_request_body:String}, {_request_body:String}', [7 => 3, 'p0' => 1, '_request_body' => 'text']),
]);
