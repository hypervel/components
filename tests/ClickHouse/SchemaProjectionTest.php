<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function get_object_vars;

class SchemaProjectionTest extends TestCase
{
    public function testCreateAndAlterUseTheSameCapturedProjectionBody(): void
    {
        $connection = $this->connection();
        $connection->setTablePrefix('app_');
        $define = function (Blueprint $table): void {
            $table->projection('by`tenant', function (Builder $query): void {
                $query->select(['tenant_id', new Expression('id + 1 as next_id')])
                    ->whereIn('tenant_id', [1, 2])
                    ->orderBy('tenant_id')->orderBy(new Expression('id + 1'));
            });
        };
        $logs = $connection->pretend(function () use ($connection, $define): void {
            $schema = $connection->getSchemaBuilder()->onCluster('analytics');
            $schema->create('tenant.events', function (Blueprint $table) use ($define): void {
                $table->uint64('id');
                $table->uint64('tenant_id');
                $table->orderBy('id');
                $define($table);
            });
            $schema->table('tenant.events', $define);
            $schema->table('tenant.events', fn (Blueprint $table) => $table->dropProjection('by`tenant'));
        });
        $definition = "projection `by``tenant` (select `tenant_id`, id + 1 as next_id where `tenant_id` in (CAST('1', 'Int64'), CAST('2', 'Int64')) order by `tenant_id`, id + 1)";

        $this->assertSame([
            'create table `tenant`.`app_events` on cluster `analytics` (`id` UInt64, `tenant_id` UInt64, ' . $definition . ') engine = MergeTree order by (`id`)',
            'alter table `tenant`.`app_events` on cluster `analytics` add ' . $definition,
            'alter table `tenant`.`app_events` on cluster `analytics` drop projection `by``tenant`',
        ], array_column($logs, 'query'));
        $this->assertSame([[], [], []], array_column($logs, 'bindings'));
    }

    public function testAttachmentClonesTheBuilderAndConsumesItsCallbacksOnlyOnTheClone(): void
    {
        $connection = $this->connection();
        $calls = 0;
        $query = $connection->query()->select('id')->orderBy('id');
        $query->beforeQuery(function (Builder $query) use (&$calls): void {
            ++$calls;
            $query->where('id', 7)->orderBy('tenant_id');
        });
        $original = get_object_vars($query);
        $table = new Blueprint($connection, 'events');
        $command = $table->projection('lookup', $query);

        $this->assertSame(1, $calls);
        $this->assertSame($original, get_object_vars($query));
        $this->assertSame("select `id` where `id` = CAST('7', 'Int64') order by `id`, `tenant_id`", $command['query']);
        $expected = ['alter table `events` add projection `lookup` (' . $command['query'] . ')'];
        $this->assertSame($expected, $table->toSql());
        $this->assertSame($expected, $table->toSql());
        $this->assertSame(1, $calls);
        $query->select('changed');
        $this->assertSame($expected, $table->toSql());
        $this->assertSame('select `changed` where `id` = ? order by `id` asc, `tenant_id` asc', $query->toSql());
        $this->assertSame(2, $calls);
        $this->assertSame('select * order by `id` desc', $connection->query()->orderByDesc('id')->toSql());
    }

    public function testRawAndInOrderOfExpressionsKeepTheirBindingOrder(): void
    {
        $connection = $this->connection();
        $query = $connection->query()->selectRaw('? as label', ['selected'])
            ->where('id', Parameter::of(Type::uint64(), 7))
            ->orderByRaw('id + ?', [8])->orderBy('id')->inOrderOf('tenant_id', [9, 10]);
        $table = new Blueprint($connection, 'events');
        $command = $table->projection('lookup', $query);

        $this->assertSame("select 'selected' as label where `id` = CAST('7', 'UInt64') order by id + CAST('8', 'Int64'), `id`, case when `tenant_id` = CAST('9', 'Int64') then 0 when `tenant_id` = CAST('10', 'Int64') then 1 else 2 end", $command['query']);
        $this->assertSame(['selected', 7, 8, 9, 10], array_map(
            static fn ($value) => $value instanceof Parameter ? $value->value : $value,
            $query->getBindings(),
        ));
    }

    #[DataProvider('unsupportedOrdering')]
    public function testUnsupportedOrderingIsRejectedWithoutChangingTheSource(Closure $configure): void
    {
        $connection = $this->connection();
        $query = $connection->query()->select('id');
        $configure($query);
        $original = get_object_vars($query);

        try {
            (new Blueprint($connection, 'events'))->projection('lookup', $query);
            $this->fail('A projection must not silently lose ordering semantics.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('ClickHouse projections do not support', $exception->getMessage());
            $this->assertSame($original, get_object_vars($query));
        }
    }

    /**
     * Provide ordering features that have no projection sorting-key semantics.
     */
    public static function unsupportedOrdering(): iterable
    {
        yield 'descending' => [fn (Builder $query) => $query->orderByDesc('id')];
        yield 'fill' => [fn (Builder $query) => $query->orderByWithFill('id', from: 0, to: 10)];
        yield 'empty fill' => [fn (Builder $query) => $query->orderByWithFill('id')];
        yield 'interpolation' => [fn (Builder $query) => $query->interpolate()];
        yield 'callback descending' => [fn (Builder $query) => $query->beforeQuery(fn (Builder $inner) => $inner->orderByDesc('id'))];
    }

    #[DataProvider('requestOverrides')]
    public function testRequestOptionsCannotDisappearInsideDefinitions(Closure $configure): void
    {
        $connection = $this->connection();

        foreach ([false, true] as $deferred) {
            $query = $connection->query()->select('id');
            $deferred ? $query->beforeQuery($configure) : $configure($query);
            $table = new Blueprint($connection, 'events');

            try {
                $table->projection('lookup', $query);
                $this->fail('Definition bodies must reject request-only options.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Request options belong to the schema operation, not a projection query.', $exception->getMessage());
                $this->assertSame([], $table->getCommands());
            }
        }
    }

    /**
     * Provide every request-only option, including zero-looking values.
     */
    public static function requestOverrides(): iterable
    {
        yield 'settings' => [fn (Builder $query) => $query->settings(['max_threads' => 0])];
        yield 'identity' => [fn (Builder $query) => $query->queryId('0')];
        yield 'timeout' => [fn (Builder $query) => $query->timeout(1)];
        yield 'progress' => [fn (Builder $query) => $query->onProgress(static function (): void {})];
        yield 'retry' => [fn (Builder $query) => $query->retryOnConnectionLoss(false)];
        yield 'external table' => [fn (Builder $query) => $query->externalTable(ExternalTable::fromRows('targets', ['id' => 'UInt64'], []))];
        yield 'stream engine' => [fn (Builder $query) => $query->allowStreamLikeDirectSelect()];
        yield 'upload compression' => [fn (Builder $query) => $query->compressUploads(false)];
    }

    public function testResetOptionsAreAllowedAndServerOwnedClausesAreNotDiscarded(): void
    {
        $connection = $this->connection();
        $query = $connection->query()->select('id')->from('events')->limit(1)
            ->queryId('temporary')->queryId(null)->timeout(1)->timeout(null)
            ->retryOnConnectionLoss(false)->retryOnConnectionLoss()
            ->allowStreamLikeDirectSelect()->allowStreamLikeDirectSelect(false)
            ->compressUploads(false)->compressUploads();
        $command = (new Blueprint($connection, 'events'))->projection('lookup', $query);

        $this->assertSame('select `id` from `events` limit 1', $command['query']);
    }

    /**
     * Construct real compilers without opening any endpoint.
     */
    protected function connection(): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        );
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
