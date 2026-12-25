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
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SkipIndexDefinition;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Schema\Blueprint as BaseBlueprint;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_fill;

class SchemaTableTest extends TestCase
{
    public function testDatabaseCommandsPreserveWholeNamesAndTheConfiguredCluster(): void
    {
        $connection = $this->connection(['cluster' => 'analytics`cluster']);
        $connection->setTablePrefix('app_');
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder();
            $this->assertTrue($schema->createDatabase('tenant.data'));
            $this->assertTrue($schema->dropDatabaseIfExists('tenant.data'));
        });

        $this->assertSame([
            'create database `tenant.data` on cluster `analytics``cluster`',
            'drop database if exists `tenant.data` on cluster `analytics``cluster` sync',
        ], array_column($logs, 'query'));
    }

    public function testCreateCompilesKeysIndexesAndTableOptionsOnce(): void
    {
        $connection = $this->connection(['cluster' => 'analytics`cluster']);
        $connection->setTablePrefix('app_');
        $logs = $connection->pretend(function () use ($connection): void {
            $connection->getSchemaBuilder()->create('tenant.events', function (Blueprint $table): void {
                $table->uint64('tenant_id');
                $table->uint64('id');
                $table->dateTime('at', 0);
                $table->string('service')->lowCardinality()->codec('ZSTD(3)');
                $table->engine('ReplacingMergeTree');
                $table->partitionBy('toYYYYMM(at)');
                $table->sampleBy('tenant_id');
                $table->primary(['tenant_id']);
                $table->orderBy('tenant_id', 'id');
                $index = $table->skipIndex('service_set', new Expression('service'), 'set(100)', 4);
                $this->assertInstanceOf(SkipIndexDefinition::class, $index);
                $this->assertSame($index, $index->granularity(2));
                $table->ttl('at + INTERVAL 1 YEAR DELETE');
                $table->settings(['index_granularity' => 8192]);
                $table->lightweightUpdates();
                $table->settings(['index_granularity' => 4096]);
                $table->comment("owner's events");
            });
        });

        $this->assertSame([
            "create table `tenant`.`app_events` on cluster `analytics``cluster` (`tenant_id` UInt64, `id` UInt64, `at` DateTime, `service` LowCardinality(String) codec(ZSTD(3)), index `service_set` service type set(100) granularity 2) engine = ReplacingMergeTree partition by toYYYYMM(at) sample by tenant_id primary key (`tenant_id`) order by (`tenant_id`, `id`) ttl at + INTERVAL 1 YEAR DELETE settings `index_granularity` = 4096, `enable_block_number_column` = 1, `enable_block_offset_column` = 1 comment 'owner\\'s events'",
        ], array_column($logs, 'query'));
    }

    public function testMigrationLedgerUsesItsOwnEngineAndTheNormalSchemaPolicy(): void
    {
        $connection = $this->connection(['engine' => 'ReplacingMergeTree', 'cluster' => 'configured']);
        $connection->setTablePrefix('app_');
        $logs = $connection->pretend(fn () => $connection->getSchemaBuilder()->createMigrationRepositoryTable('tenant.migrations'));
        $this->assertSame([
            'create table `tenant`.`app_migrations` on cluster `configured` (`migration` String, `batch` UInt64) engine = MergeTree order by (`batch`, `migration`)',
        ], array_column($logs, 'query'));

        $connection = $this->connection(['migrations_engine' => "ReplicatedMergeTree('/ledgers/{shard}', '{replica}')", 'cluster' => 'configured']);
        $schema = $connection->getSchemaBuilder()->withoutCluster();
        $resolved = false;
        $schema->blueprintResolver(function ($connection, $table, $callback) use (&$resolved): SchemaTableBlueprint {
            $resolved = true;

            return new SchemaTableBlueprint($connection, $table, $callback);
        });
        $logs = $connection->pretend(fn () => $schema->createMigrationRepositoryTable('migrations'));
        $this->assertTrue($resolved);
        $this->assertSame([
            "create table `migrations` (`migration` String, `batch` UInt64) engine = ReplicatedMergeTree('/ledgers/{shard}', '{replica}') order by (`batch`, `migration`)",
        ], array_column($logs, 'query'));
    }

    #[DataProvider('invalidConfiguredEngines')]
    public function testEngineConfigurationFailsBeforeExecution(string $operation, mixed $engine): void
    {
        $option = $operation === 'ledger' ? 'migrations_engine' : 'engine';
        $connection = $this->connection([$option => $engine]);
        $schema = $connection->getSchemaBuilder();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($option . ' must be a nonempty engine expression');

        match ($operation) {
            'table' => $schema->create('events', fn (Blueprint $table) => $table->uint64('id')),
            'view' => $schema->createMaterializedView('events', fn (MaterializedViewDefinition $view) => $view->as($connection->query()->selectRaw('1 as id'))),
            'ledger' => $schema->createMigrationRepositoryTable('migrations'),
        };
    }

    /**
     * Reject malformed configuration while leaving native engine semantics to ClickHouse.
     */
    public static function invalidConfiguredEngines(): iterable
    {
        foreach (['table', 'view', 'ledger'] as $operation) {
            foreach (['', '  ', false, 1, []] as $engine) {
                yield [$operation, $engine];
            }
        }
    }

    #[DataProvider('configuredEngines')]
    public function testTableAndOwnedViewShareTheConfiguredDefault(?string $engine, string $expected): void
    {
        $connection = $this->connection(['engine' => $engine]);
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder();
            $schema->create('events', function (Blueprint $table): void {
                $table->uint64('id');
                $table->orderBy('id');
            });
            $schema->createMaterializedView('view', fn (MaterializedViewDefinition $view) => $view
                ->orderBy('id')->as($connection->query()->selectRaw('1 as id')));
        });

        $this->assertSame([
            'create table `events` (`id` UInt64) engine = ' . $expected . ' order by (`id`)',
            'create materialized view `view` engine = ' . $expected . ' order by (`id`) as select 1 as id',
        ], array_column($logs, 'query'));
    }

    /**
     * Preserve the fallback and developer-authored engine expressions.
     */
    public static function configuredEngines(): iterable
    {
        yield 'fallback' => [null, 'MergeTree'];
        yield 'custom' => ['ReplacingMergeTree(id)', 'ReplacingMergeTree(id)'];
    }

    public function testExplicitStorageChoicesDoNotValidateAnUnusedDefault(): void
    {
        $connection = $this->connection(['engine' => []]);
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder();
            $schema->create('events', function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });
            $schema->createMaterializedView('owned', fn (MaterializedViewDefinition $view) => $view
                ->engine('Memory')->as($connection->query()->selectRaw('1 as id')));
            $schema->createMaterializedView('targeted', fn (MaterializedViewDefinition $view) => $view
                ->to('events')->as($connection->query()->selectRaw('1 as id')));
            $schema->createMigrationRepositoryTable('migrations');
        });

        $this->assertSame([
            'create table `events` (`id` UInt64) engine = Memory',
            'create materialized view `owned` engine = Memory as select 1 as id',
            'create materialized view `targeted` to `events` as select 1 as id',
            'create table `migrations` (`migration` String, `batch` UInt64) engine = MergeTree order by (`batch`, `migration`)',
        ], array_column($logs, 'query'));
    }

    #[DataProvider('mergeTreeEngines')]
    public function testEveryMergeTreeFamilyRequiresAnExplicitSortingKey(string $engine): void
    {
        $connection = $this->connection(['engine' => $engine]);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('explicit orderBy()');

        $connection->pretend(fn () => $connection->getSchemaBuilder()->create('events', fn (Blueprint $table) => $table->uint64('id')));
    }

    /**
     * Provide native engine names whose sorting-key decision must be explicit.
     */
    public static function mergeTreeEngines(): iterable
    {
        foreach (['MergeTree', 'ReplacingMergeTree', 'ReplicatedSummingMergeTree(\'/path\', \'replica\')', 'SharedAggregatingMergeTree', '  `MergeTree`', '"MergeTree"'] as $engine) {
            yield [$engine];
        }
    }

    public function testEmptySortingAndNonMergeTreeEnginesRemainDeliberateChoices(): void
    {
        $connection = $this->connection();
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder();
            $schema->create('unsorted', function (Blueprint $table): void {
                $table->uint64('id');
                $table->orderBy();
            });
            $schema->create('memory', function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });
        });

        $this->assertSame([
            'create table `unsorted` (`id` UInt64) engine = MergeTree order by tuple()',
            'create table `memory` (`id` UInt64) engine = Memory',
        ], array_column($logs, 'query'));
    }

    public function testFluentPrimaryAndExpressionSortingKeepTheirNativeMeaning(): void
    {
        $connection = $this->connection();
        $table = new Blueprint($connection, 'events');
        $table->create();
        $table->uint64('tenant.id')->primary();
        $table->orderBy(columns: ['tenant.id', new Expression('cityHash64(id)')]);

        $expected = ['create table `events` (`tenant.id` UInt64) engine = MergeTree primary key (`tenant.id`) order by (`tenant.id`, cityHash64(id))'];
        $this->assertSame($expected, $table->toSql());
        $this->assertSame($expected, $table->toSql());
    }

    public function testPrimaryAndSortingExpressionsNeedNotHaveIdenticalSpelling(): void
    {
        $table = new Blueprint($this->connection(), 'events');
        $table->create();
        $table->uint64('id');
        $table->uint64('tenant_id');
        $table->primary('id');
        $table->orderBy([new Expression('id')], 'tenant_id');

        $this->assertSame([
            'create table `events` (`id` UInt64, `tenant_id` UInt64) engine = MergeTree primary key (`id`) order by (id, `tenant_id`)',
        ], $table->toSql());
    }

    public function testPrimaryKeyCanUseASortingExpression(): void
    {
        $table = new Blueprint($this->connection(), 'events');
        $table->create();
        $table->uint64('id');
        $key = new Expression('cityHash64(id)');
        $table->primary([$key]);
        $table->orderBy($key);

        $this->assertSame([
            'create table `events` (`id` UInt64) engine = MergeTree primary key (cityHash64(id)) order by (cityHash64(id))',
        ], $table->toSql());
    }

    public function testKeyValueEnginesCompilePrimaryKeysWithoutSortingKeys(): void
    {
        foreach (['EmbeddedRocksDB', "KeeperMap('/keys')"] as $engine) {
            $table = new Blueprint($this->connection(), 'keys');
            $table->create();
            $table->uint64('id')->primary();
            $table->string('value');
            $table->engine($engine);

            $this->assertSame([
                'create table `keys` (`id` UInt64, `value` String) engine = ' . $engine . ' primary key (`id`)',
            ], $table->toSql());
        }
    }

    public function testMultiplePrimaryDeclarationsFailBeforeOneCanBeDiscarded(): void
    {
        $table = new Blueprint($this->connection(), 'events');
        $table->create();
        $table->uint64('id')->primary();
        $table->uint64('tenant_id')->primary();
        $table->orderBy('id', 'tenant_id');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only one primary key');
        $table->toSql();
    }

    public function testAlterAndDropKeepCommandOrderPrefixAndCluster(): void
    {
        $connection = $this->connection(['cluster' => 'cluster']);
        $connection->setTablePrefix('app_');
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder();
            $schema->table('events', function (Blueprint $table): void {
                $table->string('nested.label')->first();
                $table->renameColumn('nested.label', 'nested.name');
                $table->skipIndex('name_index', 'nested.name', 'bloom_filter(0.01)');
                $table->orderBy('tenant_id', 'id');
                $table->sampleBy('tenant_id');
                $table->ttl('at + INTERVAL 2 YEAR');
                $table->settings(['index_granularity' => 4096]);
                $table->comment('updated');
                $table->dropColumn(['old.name', 'unused']);
            });
            $schema->rename('events', 'other.events');
            $schema->drop('events');
            $schema->dropIfExists('events');
        });

        $this->assertSame([
            'alter table `app_events` on cluster `cluster` add column `nested.label` String first',
            'alter table `app_events` on cluster `cluster` rename column `nested.label` to `nested.name`',
            'alter table `app_events` on cluster `cluster` add index `name_index` nested.name type bloom_filter(0.01) granularity 1',
            'alter table `app_events` on cluster `cluster` modify order by (`tenant_id`, `id`)',
            'alter table `app_events` on cluster `cluster` modify sample by tenant_id',
            'alter table `app_events` on cluster `cluster` modify ttl at + INTERVAL 2 YEAR',
            'alter table `app_events` on cluster `cluster` modify setting `index_granularity` = 4096',
            "alter table `app_events` on cluster `cluster` modify comment 'updated'",
            'alter table `app_events` on cluster `cluster` drop column `old.name`',
            'alter table `app_events` on cluster `cluster` drop column `unused`',
            'rename table `app_events` to `other`.`app_events` on cluster `cluster`',
            'drop table `app_events` on cluster `cluster` sync',
            'drop table if exists `app_events` on cluster `cluster` sync',
        ], array_column($logs, 'query'));
    }

    public function testClusterOverrideAndRemovalAreExplicit(): void
    {
        $table = new Blueprint($this->connection(['cluster' => 'default_cluster']), 'events');
        $table->drop();
        $this->assertSame($table, $table->onCluster('other'));
        $this->assertSame(['drop table `events` on cluster `other` sync'], $table->toSql());
        $this->assertSame($table, $table->onCluster());
        $this->assertSame(['drop table `events` on cluster `default_cluster` sync'], $table->toSql());
        $this->assertSame($table, $table->withoutCluster());
        $this->assertSame(['drop table `events` sync'], $table->toSql());

        $this->expectException(InvalidArgumentException::class);
        (new Blueprint($this->connection(), 'events'))->onCluster();
    }

    public function testSchemaBuildersKeepIndependentClusterChoices(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);
        $schema = $connection->getSchemaBuilder();
        $other = $connection->getSchemaBuilder();
        $this->assertNotSame($schema, $other);
        $this->assertSame($schema, $schema->onCluster('selected'));

        $logs = $connection->pretend(function () use ($schema, $other): void {
            $schema->createDatabase('tenant');
            $schema->drop('events');
            $other->drop('events');
            $this->assertSame($schema, $schema->withoutCluster());
            $schema->dropDatabaseIfExists('tenant');
            $schema->rename('events', 'archived');
            $this->assertSame($schema, $schema->onCluster());
            $schema->dropIfExists('events');
        });

        $this->assertSame([
            'create database `tenant` on cluster `selected`',
            'drop table `events` on cluster `selected` sync',
            'drop table `events` on cluster `configured` sync',
            'drop database if exists `tenant` sync',
            'rename table `events` to `archived`',
            'drop table if exists `events` on cluster `configured` sync',
        ], array_column($logs, 'query'));
        $this->assertSame('configured', $connection->getConfig('cluster'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No ClickHouse cluster is configured');
        $this->connection()->getSchemaBuilder()->onCluster();
    }

    public function testDirectTableCommandsRespectQualificationClusterAndPretend(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);
        $connection->setTablePrefix('app_');
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder()->onCluster('selected');
            $schema->detach('tenant.events');
            $schema->attach('tenant.events');
            $schema->detach('tenant.events', permanently: true);
            $schema->exchange('tenant.events', 'other.archive');
            $schema->truncate('tenant.events');
            $schema->withoutCluster()->attach('events');
        });

        $this->assertSame([
            'detach table `tenant`.`app_events` on cluster `selected` sync',
            'attach table `tenant`.`app_events` on cluster `selected`',
            'detach table `tenant`.`app_events` on cluster `selected` permanently sync',
            'exchange tables `tenant`.`app_events` and `other`.`app_archive` on cluster `selected`',
            'truncate table `tenant`.`app_events` on cluster `selected`',
            'attach table `app_events`',
        ], array_column($logs, 'query'));
        $this->assertSame(array_fill(0, 6, []), array_column($logs, 'bindings'));
        $this->assertFalse($connection->hasModifiedRecords());
    }

    public function testBuilderClusterDefaultsPrecedeCallbacksAndPreserveResolvers(): void
    {
        $connection = $this->connection(['cluster' => 'configured']);

        foreach ([false, true] as $resolve) {
            foreach (['create', 'table'] as $method) {
                $schema = $connection->getSchemaBuilder()->onCluster('selected');
                $resolved = [];

                if ($resolve) {
                    $schema->blueprintResolver(function ($connection, $table, $callback) use (&$resolved): SchemaTableBlueprint {
                        $resolved[] = $callback !== null;

                        return new SchemaTableBlueprint($connection, $table, $callback);
                    });
                }

                $logs = $connection->pretend(function () use ($schema, $method, $resolve): void {
                    $schema->{$method}('events', function (Blueprint $table) use ($method, $resolve): void {
                        $this->assertSame('selected', $table->cluster);
                        $this->assertSame($resolve, $table instanceof SchemaTableBlueprint);
                        $table->withoutCluster();
                        $table->string('name');

                        if ($method === 'create') {
                            $table->engine('Memory');
                        }
                    });
                    $schema->withoutCluster()->{$method}('other', function (Blueprint $table) use ($method): void {
                        $this->assertNull($table->cluster);
                        $table->onCluster('explicit');
                        $table->string('name');

                        if ($method === 'create') {
                            $table->engine('Memory');
                        }
                    });
                });

                $this->assertSame($method === 'create' ? [
                    'create table `events` (`name` String) engine = Memory',
                    'create table `other` on cluster `explicit` (`name` String) engine = Memory',
                ] : [
                    'alter table `events` add column `name` String',
                    'alter table `other` on cluster `explicit` add column `name` String',
                ], array_column($logs, 'query'));
                $this->assertSame($resolve ? [$method === 'table', $method === 'table'] : [], $resolved);
            }
        }
    }

    #[DataProvider('invalidTimeouts')]
    public function testSchemaTimeoutRejectsNonpositiveValues(int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Timeout must be greater than zero.');
        $this->connection()->getSchemaBuilder()->timeout($seconds);
    }

    /**
     * Provide invalid execution deadlines.
     */
    public static function invalidTimeouts(): iterable
    {
        yield [0];
        yield [-1];
    }

    public function testBlueprintResolverKeepsApplicationSubclasses(): void
    {
        $connection = $this->connection();
        $schema = $connection->getSchemaBuilder();
        $calls = 0;
        $schema->blueprintResolver(function ($connection, $table, $callback) use (&$calls): SchemaTableBlueprint {
            ++$calls;

            return new SchemaTableBlueprint($connection, $table, $callback);
        });
        $logs = $connection->pretend(fn () => $schema->create('events', function (SchemaTableBlueprint $table): void {
            $table->uint64('id');
            $table->orderBy();
        }));

        $this->assertSame(1, $calls);
        $this->assertCount(1, $logs);

        $schema->blueprintResolver(fn ($connection, $table, $callback) => new BaseBlueprint($connection, $table, $callback));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Blueprint subclass');
        $schema->drop('events');
    }

    #[DataProvider('unsupportedTableOperations')]
    public function testUnsupportedRelationalContractsFailClearly(Closure $operation): void
    {
        $table = new Blueprint($this->connection(), 'events');
        $this->expectException(LogicException::class);
        $operation($table);
        $table->toSql();
    }

    /**
     * Provide relational contracts that must not become skipped or reinterpreted commands.
     */
    public static function unsupportedTableOperations(): iterable
    {
        foreach (['index', 'unique', 'fullText', 'spatialIndex', 'dropPrimary', 'dropIndex', 'dropUnique', 'foreign'] as $method) {
            yield $method => [fn (Blueprint $table) => $table->{$method}('id')];
        }

        yield [fn (Blueprint $table) => $table->renameIndex('old', 'new')];
        yield [fn (Blueprint $table) => $table->rawIndex('id', 'name')];
        yield [fn (Blueprint $table) => $table->primary('id', 'named')];
        yield [fn (Blueprint $table) => $table->primary('id', algorithm: 'hash')];
        yield [fn (Blueprint $table) => $table->partitionBy('id')];
        yield [fn (Blueprint $table) => $table->primary('id')];
        yield [function (Blueprint $table): void {
            $table->create();
            $table->temporary();
            $table->engine('Memory');
        }];
    }

    public function testSkipIndexGranularityIsValidatedAtItsTypedBoundary(): void
    {
        $table = new Blueprint($this->connection(), 'events');
        $this->expectException(InvalidArgumentException::class);
        $table->skipIndex('bad', 'id', 'minmax', 0);
    }

    public function testAnUncompiledExtensionCommandIsNotSilentlyIgnored(): void
    {
        $table = new SchemaTableBlueprint($this->connection(), 'events');
        $table->unsupportedCommand();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not support the [unsupported] schema command');
        $table->toSql();
    }

    /**
     * Build the real schema execution path without an endpoint or application.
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

class SchemaTableBlueprint extends Blueprint
{
    /**
     * Add an extension command without a corresponding grammar compiler.
     */
    public function unsupportedCommand(): void
    {
        $this->addCommand('unsupported');
    }
}
