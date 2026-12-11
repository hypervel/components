<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SqlSecurity;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function strtolower;

class MaterializedViewTest extends TestCase
{
    public function testBoundIncrementalViewPopulatesThenFiltersNewInsertsAndCanBeReplaced(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $source = 'mv_source_' . strtolower(Str::random(16));
        $target = 'mv_target_' . strtolower(Str::random(16));
        $view = 'mv_' . strtolower(Str::random(16));

        try {
            foreach ([$source, $target] as $table) {
                $schema->create($table, function (Blueprint $table): void {
                    $table->uint64('id');
                    $table->uint64('tenant_id');
                    $table->engine('Memory');
                });
            }
            $connection->table($source)->insert([['id' => 1, 'tenant_id' => 7], ['id' => 2, 'tenant_id' => 8]]);
            $schema->createMaterializedView($view, fn (MaterializedViewDefinition $view) => $view->to($target)->populate()
                ->sqlSecurity(SqlSecurity::Definer)->as(fn (Builder $query) => $query->from($source)
                ->select(['id', 'tenant_id'])->where('tenant_id', Parameter::of(Type::uint64(), 7))));
            $this->assertSame(['1'], $connection->table($target)->orderBy('id')->pluck('id')->all());
            $definition = $connection->scalar('select create_table_query from system.tables where database = currentDatabase() and name = ?', [$view], false);
            $this->assertStringContainsString("_CAST(7, 'UInt64')", $definition);
            $this->assertStringContainsString('SQL SECURITY DEFINER', $definition);
            $this->assertStringNotContainsString('{', $definition);

            $connection->table($source)->insert([['id' => 3, 'tenant_id' => 7], ['id' => 4, 'tenant_id' => 8]]);
            $this->assertSame(['1', '3'], $connection->table($target)->orderBy('id')->pluck('id')->all());
            $schema->createOrReplaceMaterializedView($view, fn (MaterializedViewDefinition $view) => $view->to($target)
                ->as(fn (Builder $query) => $query->from($source)->select(['id', 'tenant_id'])->where('tenant_id', 8)));
            $this->assertSame(['1', '3'], $connection->table($target)->orderBy('id')->pluck('id')->all());
            $connection->table($source)->insert([['id' => 5, 'tenant_id' => 8], ['id' => 6, 'tenant_id' => 7]]);
            $this->assertSame(['1', '3', '5'], $connection->table($target)->orderBy('id')->pluck('id')->all());
        } finally {
            try {
                $schema->dropIfExists($view);
            } finally {
                try {
                    $schema->dropIfExists($target);
                } finally {
                    $schema->dropIfExists($source);
                }
            }
        }
    }

    public function testRefreshableOwnedViewPersistsAllSettingsAndSupportsReplaceAndAppend(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $source = 'mv_source_' . strtolower(Str::random(16));
        $name = 'mv_' . strtolower(Str::random(16));
        $refresh = function () use ($connection, $name): void {
            foreach (['refresh', 'wait'] as $command) {
                $connection->statementResult('system ' . $command . ' view ' . $connection->getQueryGrammar()->wrapTable($name), options: QueryOptions::make()->timeout(30));
            }
        };

        try {
            $schema->create($source, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('tenant_id');
                $table->engine('Memory');
            });
            $connection->table($source)->insert(['id' => 1, 'tenant_id' => 7]);
            $schema->createMaterializedView($name, fn (MaterializedViewDefinition $view) => $view
                ->orderBy('id')->partitionBy('tenant_id')->settings(['index_granularity' => 1024])
                ->refreshEvery('1 HOUR', '5 MINUTE')->randomizeFor('1 MINUTE')
                ->refreshSettings(['refresh_retries' => 3])->querySettings(['max_threads' => 2])->empty()
                ->definer($connection->getConfig('username'))->comment('tenant summary')
                ->as(fn (Builder $query) => $query->from($source)->select(['id', 'tenant_id'])));

            $this->assertSame(0, $connection->table($name)->count());
            $definition = $connection->scalar('select create_table_query from system.tables where database = currentDatabase() and name = ?', [$name], false);
            $this->assertStringContainsString('REFRESH EVERY 1 HOUR OFFSET 5 MINUTE RANDOMIZE FOR 1 MINUTE SETTINGS refresh_retries = 3', $definition);
            $this->assertStringContainsString('ENGINE = MergeTree', $definition);
            $this->assertStringContainsString('SETTINGS index_granularity = 1024', $definition);
            $this->assertStringContainsString("COMMENT 'tenant summary' AS SELECT", $definition);
            $this->assertStringContainsString('DEFINER = ' . $connection->getConfig('username') . ' SQL SECURITY DEFINER', $definition);
            $this->assertStringEndsWith('SETTINGS max_threads = 2', $definition);

            $refresh();
            $this->assertSame(1, $connection->table($name)->count());
            $connection->table($source)->insert(['id' => 2, 'tenant_id' => 7]);
            $refresh();
            $this->assertSame(2, $connection->table($name)->count());

            $schema->createOrReplaceMaterializedView($name, fn (MaterializedViewDefinition $view) => $view
                ->orderBy('id')->refreshAfter('1 HOUR')->append()->empty()
                ->as(fn (Builder $query) => $query->from($source)->select(['id', 'tenant_id'])));
            $this->assertSame(0, $connection->table($name)->count());
            $refresh();
            $this->assertSame(2, $connection->table($name)->count());
            $refresh();
            $this->assertSame(4, $connection->table($name)->count());
        } finally {
            try {
                $schema->dropIfExists($name);
            } finally {
                $schema->dropIfExists($source);
            }
        }
    }

    #[DataProvider('nativeRestrictions')]
    public function testExpressibleNativeRestrictionsKeepTheServerExplanation(Closure $configure, string $message): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $target = 'mv_target_' . strtolower(Str::random(16));
        $name = 'mv_' . strtolower(Str::random(16));

        try {
            $schema->create($target, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });

            try {
                $schema->createMaterializedView($name, function (MaterializedViewDefinition $view) use ($target, $configure): void {
                    $view->to($target)->as(fn (Builder $query) => $query->selectRaw('toUInt64(1) as id'));
                    $configure($view);
                });
                $this->fail('The native materialized-view restriction should be reported.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        } finally {
            try {
                $schema->dropIfExists($name);
            } finally {
                $schema->dropIfExists($target);
            }
        }
    }

    /**
     * Leave valid SQL with unsupported materialized-view semantics to ClickHouse.
     */
    public static function nativeRestrictions(): iterable
    {
        yield 'empty incremental target' => [fn (MaterializedViewDefinition $view) => $view->empty(), "both 'TO [db].[table]' and 'EMPTY'"];
        yield 'refresh populate' => [fn (MaterializedViewDefinition $view) => $view->refreshEvery('1 HOUR')->populate(), 'the first refresh fills the view'];
        yield 'invoker' => [fn (MaterializedViewDefinition $view) => $view->sqlSecurity(SqlSecurity::Invoker), 'INVOKER'];
    }
}
