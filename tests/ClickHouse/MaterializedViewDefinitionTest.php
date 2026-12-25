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
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SqlSecurity;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function get_object_vars;

class MaterializedViewDefinitionTest extends TestCase
{
    public function testThreeSettingsDomainsAndBindingsStayInTheirOwnClauses(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);
        $connection->setTablePrefix('app_');
        $executed = [];
        $connection->beforeExecuting(static function (string $sql, array $bindings) use (&$executed): void {
            $executed[] = [$sql, $bindings];
        });
        $logs = $connection->pretend(fn () => $connection->getSchemaBuilder()->onCluster('selected')->createMaterializedView(
            'tenant.summary',
            function (MaterializedViewDefinition $view): void {
                $this->assertSame('selected', $view->cluster);
                $view->engine('MergeTree')->partitionBy('period')->primary('id')->orderBy('id', 'period')
                    ->sampleBy(new Expression('id'))->ttl('at + INTERVAL 1 YEAR')
                    ->settings(['index_granularity' => 8192])->settings(['index_granularity' => 1024])
                    ->refreshEvery('1 HOUR', '5 MINUTE')->randomizeFor('2 MINUTE')
                    ->dependsOn('tenant.source_view')->refreshSettings(['refresh_retries' => 1])
                    ->refreshSettings(['refresh_retries' => 3])->append()->empty()
                    ->definer('service`user')->sqlSecurity(SqlSecurity::Definer)->comment("owner's summary")
                    ->querySettings(['max_threads' => 4])->querySettings(['max_threads' => 2])
                    ->as(fn (Builder $query) => $query->from('tenant.source')->select(['id', 'period', 'at'])->where('id', 7));
            },
        ));

        $this->assertSame([[
            "create materialized view `tenant`.`app_summary` on cluster `selected` refresh every 1 HOUR offset 5 MINUTE randomize for 2 MINUTE depends on `tenant`.`app_source_view` settings `refresh_retries` = 3 append engine = MergeTree partition by period primary key (`id`) order by (`id`, `period`) sample by id ttl at + INTERVAL 1 YEAR settings `index_granularity` = 1024 empty definer = `service``user` sql security definer comment 'owner\\'s summary' as select `id`, `period`, `at` from `tenant`.`app_source` where `id` = ? settings `max_threads` = 2",
            [7],
        ]], $executed);
        $this->assertCount(1, $logs);
        $this->assertFalse($connection->hasModifiedRecords());
    }

    public function testAsCapturesSqlAndBindingsWithoutMutatingOrRetainingTheCallerBuilder(): void
    {
        $connection = $this->connection();
        $calls = 0;
        $query = $connection->query()->from('events')->select('id')->beforeQuery(function (Builder $query) use (&$calls): void {
            ++$calls;
            $query->where('id', 42);
        });
        $original = get_object_vars($query);
        $view = new MaterializedViewDefinition($connection, 'summary');

        $this->assertSame($view, $view->as($query));
        $this->assertSame('select `id` from `events` where `id` = ?', $view->query);
        $this->assertSame([42], $view->bindings);
        $this->assertSame($original, get_object_vars($query));
        $this->assertSame(1, $calls);
        $query->select('changed');
        $this->assertSame('select `id` from `events` where `id` = ?', $view->query);
        $view->as(fn (Builder $query) => $query->selectRaw('? as id', [7]));
        $this->assertSame('select ? as id', $view->query);
        $this->assertSame([7], $view->bindings);
        $this->assertSame(1, $calls);
    }

    #[DataProvider('requestOptions')]
    public function testBodyRequestOptionsAreRejectedEvenWhenAddedByCallbacks(Closure $configure): void
    {
        $connection = $this->connection();
        $view = (new MaterializedViewDefinition($connection, 'summary'))->as($connection->query()->selectRaw('1'));

        foreach ([false, true] as $deferred) {
            $query = $connection->query()->select('id');
            $deferred ? $query->beforeQuery($configure) : $configure($query);

            try {
                $view->as($query);
                $this->fail('A materialized view must not discard request options.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('Use querySettings()', $exception->getMessage());
                $this->assertSame('select 1', $view->query);
                $this->assertSame([], $view->bindings);
            }
        }
    }

    /**
     * Provide all request-only options independently of persisted SELECT settings.
     */
    public static function requestOptions(): iterable
    {
        yield 'settings' => [fn (Builder $query) => $query->settings(['max_threads' => 2])];
        yield 'identity' => [fn (Builder $query) => $query->queryId('0')];
        yield 'timeout' => [fn (Builder $query) => $query->timeout(1)];
        yield 'progress' => [fn (Builder $query) => $query->onProgress(static function (): void {})];
        yield 'retry' => [fn (Builder $query) => $query->retryOnConnectionLoss(false)];
        yield 'external' => [fn (Builder $query) => $query->externalTable(ExternalTable::fromRows('ids', ['id' => 'UInt64'], []))];
        yield 'stream' => [fn (Builder $query) => $query->allowStreamLikeDirectSelect()];
    }

    public function testOwnedStorageUsesTheTableEngineDefaultAndExplicitEmptySorting(): void
    {
        foreach ([[], ['engine' => 'Memory'], ['engine' => 'ReplacingMergeTree']] as $config) {
            $connection = $this->connection($config);
            $view = (new MaterializedViewDefinition($connection, 'summary'))
                ->orderBy()->as($connection->query()->selectRaw('1 as id'));

            $this->assertSame('create materialized view `summary` engine = ' . ($config['engine'] ?? 'MergeTree') . ' order by tuple() as select 1 as id', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
        }
    }

    public function testMissingSelectFailsBeforeOpeningAnEndpoint(): void
    {
        $connection = $this->connection();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires a SELECT body supplied through as()');

        $connection->getSchemaBuilder()->createMaterializedView('summary', fn (MaterializedViewDefinition $view) => $view->to('target'));
    }

    public function testOwnedPrimaryAndSortingExpressionsNeedNotHaveIdenticalSpelling(): void
    {
        $connection = $this->connection();
        $view = (new MaterializedViewDefinition($connection, 'summary'))->primary('id')->orderBy([new Expression('id')], 'tenant_id')
            ->as($connection->query()->select(['id', 'tenant_id'])->from('events'));

        $this->assertSame('create materialized view `summary` engine = MergeTree primary key (`id`) order by (id, `tenant_id`) as select `id`, `tenant_id` from `events`', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
    }

    public function testOwnedKeyValueEnginesCompilePrimaryKeysWithoutSortingKeys(): void
    {
        $connection = $this->connection();

        foreach (['EmbeddedRocksDB', "KeeperMap('/keys')"] as $engine) {
            $view = (new MaterializedViewDefinition($connection, 'summary'))->engine($engine)->primary('id')
                ->as($connection->query()->select(['id', 'value'])->from('events'));

            $this->assertSame('create materialized view `summary` engine = ' . $engine . ' primary key (`id`) as select `id`, `value` from `events`', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
        }
    }

    public function testExplicitClusterRequestCannotSilentlyBecomeLocal(): void
    {
        $view = new MaterializedViewDefinition($this->connection(), 'summary');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No ClickHouse cluster is configured');

        $view->onCluster();
    }

    #[DataProvider('invalidDefinitions')]
    public function testStructuralDefinitionErrorsFailBeforeExecution(Closure $configure, string $message): void
    {
        $connection = $this->connection();
        $view = (new MaterializedViewDefinition($connection, 'summary'))->as($connection->query()->selectRaw('1 as id'));
        $configure($view);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        $connection->getSchemaGrammar()->compileCreateMaterializedView($view);
    }

    /**
     * Provide combinations whose intended clauses cannot be rendered together.
     */
    public static function invalidDefinitions(): iterable
    {
        yield 'sorting omitted' => [fn (MaterializedViewDefinition $view) => $view, 'explicit orderBy()'];
        yield 'both fill modes' => [fn (MaterializedViewDefinition $view) => $view->to('target')->populate()->empty(), 'both populate() and empty()'];
        yield 'randomization alone' => [fn (MaterializedViewDefinition $view) => $view->to('target')->randomizeFor('1 MINUTE'), 'require a schedule'];
        yield 'refresh settings alone' => [fn (MaterializedViewDefinition $view) => $view->to('target')->refreshSettings(['refresh_retries' => 1]), 'require a schedule'];
        yield 'append alone' => [fn (MaterializedViewDefinition $view) => $view->to('target')->append(), 'require a schedule'];

        foreach ([
            fn (MaterializedViewDefinition $view) => $view->engine('Memory'),
            fn (MaterializedViewDefinition $view) => $view->orderBy(),
            fn (MaterializedViewDefinition $view) => $view->primary([]),
            fn (MaterializedViewDefinition $view) => $view->partitionBy('id'),
            fn (MaterializedViewDefinition $view) => $view->sampleBy('id'),
            fn (MaterializedViewDefinition $view) => $view->ttl('at'),
            fn (MaterializedViewDefinition $view) => $view->settings(['index_granularity' => 1024]),
        ] as $index => $storage) {
            yield 'target storage ' . $index => [fn (MaterializedViewDefinition $view) => $storage($view->to('target')), 'cannot also declare owned storage'];
        }
    }

    public function testSchedulesReplaceOffsetsAndNativeDependenciesNeedNoInventedInterval(): void
    {
        $connection = $this->connection();
        $view = (new MaterializedViewDefinition($connection, 'summary'))->to('target')
            ->refreshEvery('1 HOUR', '5 MINUTE')->refreshAfter('2 HOUR')->empty()
            ->as($connection->query()->selectRaw('1 as id'));
        $this->assertNull($view->offset);
        $this->assertSame('create materialized view `summary` refresh after 2 HOUR to `target` empty as select 1 as id', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
        $view = (new MaterializedViewDefinition($connection, 'summary'))->to('target')
            ->dependsOn(['parent'], 'other.parent')->append()->as($connection->query()->selectRaw('1 as id'));
        $this->assertSame('create materialized view `summary` refresh depends on `parent`, `other`.`parent` append to `target` as select 1 as id', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
    }

    public function testSecurityKeywordsAndLiteralUsernamesHaveNoImplicitClientDefaults(): void
    {
        $connection = $this->connection();
        $view = (new MaterializedViewDefinition($connection, 'summary'))->to('target')->as($connection->query()->selectRaw('1'));

        foreach (SqlSecurity::cases() as $mode) {
            $this->assertSame($view, $view->sqlSecurity($mode));
            $this->assertSame('create materialized view `summary` to `target` sql security ' . $mode->value . ' as select 1', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
        }

        $view->sqlSecurity(null)->definer('CURRENT_USER');
        $this->assertSame('create materialized view `summary` to `target` definer = `CURRENT_USER` as select 1', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
        $view->definer(null);
        $this->assertSame('create materialized view `summary` to `target` as select 1', $connection->getSchemaGrammar()->compileCreateMaterializedView($view));
    }

    public function testCreateAndReplaceApplyClusterPolicyBeforeTheApplicationCallback(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder()->withoutCluster();
            $schema->createMaterializedView('summary', function (MaterializedViewDefinition $view): void {
                $this->assertNull($view->cluster);
                $view->onCluster()->to('target')->as(fn (Builder $query) => $query->selectRaw('1'));
            });
            $schema->onCluster('selected')->createOrReplaceMaterializedView('summary', function (MaterializedViewDefinition $view): void {
                $this->assertSame('selected', $view->cluster);
                $view->withoutCluster()->to('target')->as(fn (Builder $query) => $query->selectRaw('2'));
            });
        });

        $this->assertSame([
            'create materialized view `summary` on cluster `configured` to `target` as select 1',
            'create or replace materialized view `summary` to `target` as select 2',
        ], array_column($logs, 'query'));
        $this->assertSame('configured', $connection->getConfig('cluster'));
    }

    /**
     * Build real schema and query compilers without a reachable endpoint.
     */
    protected function connection(array $config = []): Connection
    {
        $config += ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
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
