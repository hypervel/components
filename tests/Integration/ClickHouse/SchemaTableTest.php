<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;

use function array_last;
use function strtolower;

class SchemaTableTest extends TestCase
{
    public function testDatabaseCommandsCreateAndDropAWholeQuotedName(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $database = 'schema.' . strtolower(Str::random(16));

        try {
            $this->assertTrue($schema->createDatabase($database));
            $this->assertSame('1', $connection->scalar('SELECT count() FROM system.databases WHERE name = ?', [$database], false));
            $this->assertTrue($schema->dropDatabaseIfExists($database));
            $this->assertSame('0', $connection->scalar('SELECT count() FROM system.databases WHERE name = ?', [$database], false));
            $this->assertTrue($schema->dropDatabaseIfExists($database));
        } finally {
            $schema->dropDatabaseIfExists($database);
        }
    }

    public function testNativeTableDefinitionAlterAndRenameRoundTrip(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'schema_' . strtolower(Str::random(16));
        $renamed = $table . '_renamed';

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('tenant_id');
                $table->uint64('id');
                $table->dateTime('at', 0)->default(new Expression('now()'));
                $table->string('service')->lowCardinality()->codec('ZSTD(3)');
                $table->partitionBy('toYYYYMM(at)');
                $table->sampleBy('tenant_id');
                $table->primary(['tenant_id']);
                $table->orderBy('tenant_id', 'id');
                $table->skipIndex('service_set', 'service', 'set(100)', 4);
                $table->ttl('at + INTERVAL 1 YEAR DELETE');
                $table->lightweightUpdates();
                $table->settings(['index_granularity' => 4096]);
                $table->comment("owner's events");
            });
            $this->assertTrue($schema->hasTable($table));
            $metadata = $connection->selectOne('SELECT engine, partition_key, primary_key, sorting_key, sampling_key, comment FROM system.tables WHERE database = currentDatabase() AND name = ?', [$table], false);
            $this->assertSame('MergeTree', $metadata->engine);
            $this->assertSame('toYYYYMM(at)', $metadata->partition_key);
            $this->assertSame('(tenant_id)', $metadata->primary_key);
            $this->assertSame('tenant_id, id', $metadata->sorting_key);
            $this->assertSame('tenant_id', $metadata->sampling_key);
            $this->assertSame("owner's events", $metadata->comment);

            $schema->table($table, function (Blueprint $table): void {
                $table->string('nested.label')->default('ready')->after('service');
                $table->renameColumn('nested.label', 'nested.name');
                $table->sampleBy('tenant_id');
                $table->comment('changed');
                $table->settings(['non_replicated_deduplication_window' => 100]);
            });
            $columns = $schema->describeColumns($table);
            $this->assertSame('nested.name', array_last($columns)->name);
            $this->assertSame('DEFAULT', array_last($columns)->defaultKind);
            $schema->table($table, fn (Blueprint $table) => $table->dropColumn('nested.name'));
            $this->assertCount(4, $schema->describeColumns($table));

            $schema->rename($table, $renamed);
            $this->assertFalse($schema->hasTable($table));
            $this->assertTrue($schema->hasTable($renamed));
            $schema->drop($renamed);
            $this->assertFalse($schema->hasTable($renamed));
        } finally {
            $schema->dropIfExists($table);
            $schema->dropIfExists($renamed);
        }
    }

    public function testNativePrimaryKeysAcceptEquivalentExpressionsAndRejectAnInvalidPrefix(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $name = 'primary_' . strtolower(Str::random(16));

        foreach ([false, true] as $view) {
            foreach ([true, false] as $valid) {
                try {
                    if ($view) {
                        $schema->createMaterializedView($name, function (MaterializedViewDefinition $definition) use ($connection, $valid): void {
                            $definition->primary($valid ? 'id' : 'tenant_id')->orderBy(new Expression('id'), 'tenant_id')
                                ->as($connection->query()->selectRaw('toUInt64(1) as id, toUInt64(2) as tenant_id'));
                        });
                    } else {
                        $schema->create($name, function (Blueprint $table) use ($valid): void {
                            $table->uint64('id');
                            $table->uint64('tenant_id');
                            $table->primary($valid ? 'id' : 'tenant_id');
                            $table->orderBy(new Expression('id'), 'tenant_id');
                        });
                    }

                    $this->assertTrue($valid, 'An invalid MergeTree primary-key prefix must fail.');
                    $this->assertSame('1', $connection->scalar('SELECT count() FROM system.tables WHERE database = currentDatabase() AND name = ?', [$name], false));
                } catch (QueryException $exception) {
                    $this->assertFalse($valid);
                    $this->assertInstanceOf(ClickHouseException::class, $exception->getPrevious());
                    $this->assertSame(36, $exception->getPrevious()->getCode());
                    $this->assertStringContainsString('Primary key must be a prefix of the sorting key', $exception->getMessage());
                } finally {
                    $schema->dropIfExists($name);
                }
            }
        }
    }

    public function testTemporaryBlueprintTableSurvivesStatementsInsideItsSession(): void
    {
        $connection = ClickHouse::connection();
        $table = 'temporary_' . strtolower(Str::random(16));

        $connection->session(function (Connection $connection) use ($table): void {
            $schema = $connection->getSchemaBuilder();

            try {
                $schema->create($table, function (Blueprint $table): void {
                    $table->temporary();
                    $table->engine('Memory');
                    $table->uint64('id');
                });
                $connection->table($table)->insert(['id' => 42]);
                $this->assertSame('42', $connection->table($table)->value('id'));
            } finally {
                $schema->dropIfExists($table);
            }
        });

        $this->assertFalse($connection->inSession());
    }

    public function testAttachDetachExchangeAndTruncatePreserveTheirNativeTableSemantics(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $first = 'schema_' . strtolower(Str::random(16));
        $second = $first . '_other';
        $detached = false;

        try {
            foreach ([$first, $second] as $table) {
                $schema->create($table, function (Blueprint $table): void {
                    $table->uint64('id');
                    $table->orderBy('id');
                });
            }

            $connection->table($first)->insert(['id' => 1]);
            $connection->table($second)->insert(['id' => 2]);

            foreach ([false, true] as $permanently) {
                $schema->detach($first, $permanently);
                $detached = true;
                $this->assertFalse($schema->hasTable($first));
                $schema->attach($first);
                $detached = false;
                $this->assertSame('1', $connection->table($first)->value('id'));
            }

            $schema->exchange($first, $second);
            $this->assertSame('2', $connection->table($first)->value('id'));
            $this->assertSame('1', $connection->table($second)->value('id'));
            $schema->truncate($first);
            $this->assertTrue($schema->hasTable($first));
            $this->assertSame(0, $connection->table($first)->count());
            $this->assertSame(1, $connection->table($second)->count());
        } finally {
            try {
                if ($detached) {
                    $schema->attach($first);
                }

                $schema->dropIfExists($first);
            } finally {
                $schema->dropIfExists($second);
            }
        }
    }
}
