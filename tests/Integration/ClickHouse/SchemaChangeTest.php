<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;
use LogicException;

use function array_column;
use function array_map;
use function strtolower;

class SchemaChangeTest extends TestCase
{
    public function testReplacementChangesRemoveNativeModifiersAndKeepIndexes(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'changes_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->int32('value')->default(7)->comment('old')->codec('ZSTD(3)');
                $table->dateTime('expires_at', 0)->default(new Expression('now()'))->ttl('expires_at + INTERVAL 1 YEAR');
                $table->uint64('computed')->materialized('id + 1');
                $table->uint64('alias_value')->alias('id + 2');
                $table->skipIndex('value_index', 'value', 'minmax');
                $table->orderBy('id');
            });
            $connection->table($table)->insert(['id' => 1, 'expires_at' => '2027-01-01 00:00:00']);
            $connection->enableQueryLog();
            $schema->table($table, function (Blueprint $table): void {
                $table->int64('value')->change();
                $table->dateTime('expires_at', 0)->change();
                $table->uint64('computed')->change();
                $table->uint64('alias_value')->change();
            });
            $queries = array_column($connection->getQueryLog(), 'query');
            $this->assertCount(9, $queries);
            $this->assertStringStartsWith('describe table ', $queries[0]);
            $this->assertStringContainsString('remove default, modify column `value` remove comment, modify column `value` remove codec', $queries[1]);
            $this->assertStringEndsWith('modify column `value` Int64', $queries[2]);
            $columns = $schema->describeColumns($table);
            $this->assertSame('Int64', (string) $columns[1]->type);

            foreach ($columns as $column) {
                $this->assertSame('', $column->defaultKind);
                $this->assertSame('', $column->comment);
                $this->assertSame('', $column->codec);
                $this->assertSame('', $column->ttl);
            }

            $this->assertSame('1', $connection->scalar('SELECT count() FROM system.data_skipping_indices WHERE database = currentDatabase() AND table = ?', [$table], false));
            $this->assertSame(7, $connection->table($table)->where('id', 1)->value('value'));
            $connection->table($table)->insert(['id' => 2, 'value' => 8, 'expires_at' => '2027-01-01 00:00:00', 'computed' => 9, 'alias_value' => 10]);
            $this->assertSame(8, $connection->table($table)->where('id', 2)->value('value'));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            $schema->dropIfExists($table);
        }
    }

    public function testOrderedChangesAndDryRunsUseFreshMetadataWithoutDryRunWrites(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'ordered_changes_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->string('old')->default('original')->comment('old');
                $table->string('reused')->comment('stale');
                $table->orderBy('id');
            });
            $logs = $connection->pretend(fn () => $schema->table($table, fn (Blueprint $table) => $table->string('old')->change()));
            $this->assertCount(3, $logs);
            $this->assertStringStartsWith('describe table ', $logs[0]['query']);
            $this->assertStringContainsString('remove default', $logs[1]['query']);
            $this->assertSame('DEFAULT', $schema->describeColumns($table)[1]->defaultKind);

            $schema->table($table, function (Blueprint $table): void {
                $table->renameColumn('old', 'renamed');
                $table->removeComment('renamed');
                $table->string('renamed')->change();
                $table->string('added')->default('new');
                $table->string('added')->change();
                $table->dropColumn('reused');
                $table->string('reused');
                $table->string('reused')->nullable()->change();
                $table->string('renamed')->comment('')->change();
                $table->string('renamed')->change();
            });
            $columns = $schema->describeColumns($table);
            $this->assertSame(['id', 'renamed', 'added', 'reused'], array_column($columns, 'name'));
            $this->assertSame(['', '', '', ''], array_column($columns, 'defaultKind'));
            $this->assertSame(['', '', '', ''], array_column($columns, 'comment'));
            $this->assertSame('Nullable(String)', (string) $columns[3]->type);

            $this->expectException(QueryException::class);
            $schema->table($table, fn (Blueprint $table) => $table->removeDefault('renamed'));
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testNullGeneratedModifiersSupportCreationReplacementAndRemoval(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'null_generated_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->timestamp('created_at')->useCurrent()->storedAs(null);
                $table->string('label')->default('original')->virtualAs(null);
                $table->uint64('stored')->storedAs('id + 1');
                $table->uint64('virtual')->virtualAs('id + 2');
                $table->orderBy('id');
            });
            $this->assertSame(['', 'DEFAULT', 'DEFAULT', 'MATERIALIZED', 'ALIAS'], array_column($schema->describeColumns($table), 'defaultKind'));

            $schema->table($table, function (Blueprint $table): void {
                $table->timestamp('created_at')->useCurrent()->storedAs(null)->change();
                $table->string('label')->default('replacement')->virtualAs(null)->change();
                $table->uint64('stored')->storedAs(null)->change();
                $table->uint64('virtual')->virtualAs(null)->change();
            });
            $this->assertSame(['', 'DEFAULT', 'DEFAULT', '', ''], array_column($schema->describeColumns($table), 'defaultKind'));
            $connection->table($table)->insert(['id' => 1]);
            $this->assertSame('replacement', $connection->table($table)->value('label'));

            $schema->table($table, function (Blueprint $table): void {
                $table->timestamp('created_at')->storedAs(null)->change();
                $table->string('label')->virtualAs(null)->change();
                $table->timestamp('added_at')->useCurrent()->storedAs(null);
                $table->timestamp('added_at')->storedAs(null)->change();
                $table->timestamp('added_at')->storedAs(null)->change();
            });
            $this->assertSame(['', '', '', '', '', ''], array_column($schema->describeColumns($table), 'defaultKind'));
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testEphemeralRetentionAndReplacementWorkWhileOmissionIsRejected(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'ephemeral_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('input')->ephemeral('id + 1');
                $table->uint64('plain_input')->ephemeral();
                $table->orderBy('id');
            });
            $schema->table($table, function (Blueprint $table): void {
                $table->uint64('input')->ephemeral('id + 2')->change();
                $table->uint64('plain_input')->ephemeral('id + 3')->change();
            });
            $columns = $schema->describeColumns($table);
            $this->assertSame('EPHEMERAL', $columns[1]->defaultKind);
            $this->assertSame('id + 2', $columns[1]->defaultExpression);
            $this->assertSame('EPHEMERAL', $columns[2]->defaultKind);
            $this->assertSame('id + 3', $columns[2]->defaultExpression);

            $schema->table($table, fn (Blueprint $table) => $table->uint64('plain_input')->ephemeral()->change());
            $plainColumn = $schema->describeColumns($table)[2];
            $this->assertSame('EPHEMERAL', $plainColumn->defaultKind);
            $this->assertSame("defaultValueOfTypeName('UInt64')", $plainColumn->defaultExpression);

            try {
                $schema->table($table, fn (Blueprint $table) => $table->uint64('input')->change());
                $this->fail('An omitted EPHEMERAL modifier must not be retained silently.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot remove EPHEMERAL', $exception->getMessage());
            }

            $schema->table($table, function (Blueprint $table): void {
                $table->uint64('input')->default(7)->change();
                $table->uint64('plain_input')->default(9)->change();
            });
            $columns = $schema->describeColumns($table);
            $this->assertSame('DEFAULT', $columns[1]->defaultKind);
            $this->assertSame('DEFAULT', $columns[2]->defaultKind);
            $connection->table($table)->insert(['id' => 1]);
            $this->assertSame('9', $connection->table($table)->value('plain_input'));
            $schema->table($table, function (Blueprint $table): void {
                $table->uint64('input')->change();
                $table->uint64('plain_input')->change();
            });
            $columns = $schema->describeColumns($table);
            $this->assertSame('', $columns[1]->defaultKind);
            $this->assertSame('', $columns[2]->defaultKind);
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testOmittedIncompatibleExpressionsAndAliasCodecsUseThePostRemovalSchema(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'expression_changes_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->string('default_value')->default('not_a_number');
                $table->string('materialized_value')->materialized("'not_a_number'");
                $table->uint64('alias_value')->alias('id');
                $table->orderBy('id');
            });
            $schema->table($table, function (Blueprint $table): void {
                $table->uint64('default_value')->change();
                $table->uint64('materialized_value')->change();
                $table->uint64('alias_value')->codec('ZSTD(1)')->change();
            });
            $columns = $schema->describeColumns($table);
            $this->assertSame(['UInt64', 'UInt64', 'UInt64', 'UInt64'], array_map(static fn ($column): string => (string) $column->type, $columns));
            $this->assertSame(['', '', '', ''], array_column($columns, 'defaultKind'));
            $this->assertSame('ZSTD(1)', $columns[3]->codec);
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testNonDefaultRemovalsKeepOneStatementAndPermitATypeChange(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'modifier_changes_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint32('value')->codec('Delta', 'ZSTD(3)')->comment('old');
                $table->dateTime('at', 0)->ttl('at + INTERVAL 1 YEAR');
                $table->orderBy('id');
            });
            $connection->enableQueryLog();
            $schema->table($table, function (Blueprint $table): void {
                $table->string('value')->change();
                $table->string('at')->change();
            });
            $queries = array_column($connection->getQueryLog(), 'query');
            $this->assertCount(3, $queries);
            $this->assertStringContainsString('modify column `value` String, modify column `value` remove comment, modify column `value` remove codec', $queries[1]);
            $this->assertStringContainsString('modify column `at` String, modify column `at` remove ttl', $queries[2]);
            $columns = $schema->describeColumns($table);
            $this->assertSame('String', (string) $columns[1]->type);
            $this->assertSame('String', (string) $columns[2]->type);
            $this->assertSame('', $columns[1]->codec);
            $this->assertSame('', $columns[1]->comment);
            $this->assertSame('', $columns[2]->ttl);
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            $schema->dropIfExists($table);
        }
    }

    public function testFailureOfTheDefinitionDoesNotUndoAnEarlierSuccessfulRemoval(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $table = 'failed_change_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint32('value')->default(7);
                $table->orderBy('id');
            });

            try {
                $schema->table($table, fn (Blueprint $table) => $table->string('value')->codec('NonexistentCodec')->change());
                $this->fail('The invalid codec must fail after removal rather than be ignored.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('NonexistentCodec', $exception->getMessage());
            }

            $column = $schema->describeColumns($table)[1];
            $this->assertSame('UInt32', (string) $column->type);
            $this->assertSame('', $column->defaultKind);
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testPretendedChangesRequireTheTableToExist(): void
    {
        $connection = ClickHouse::connection();
        $this->expectException(QueryException::class);
        $connection->pretend(fn () => $connection->getSchemaBuilder()->table(
            'absent_' . strtolower(Str::random(16)),
            fn (Blueprint $table) => $table->string('value')->change(),
        ));
    }
}
