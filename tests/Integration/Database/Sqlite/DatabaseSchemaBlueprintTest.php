<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\Sqlite;

use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Grammar;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_any;
use function array_column;
use function array_find;
use function str_contains;
use function str_starts_with;
use function strtolower;

class DatabaseSchemaBlueprintTest extends SqliteTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('database.connections.sqlite.foreign_key_constraints', false);
    }

    protected function setUpInCoroutine(): void
    {
        // Purge and reconnect to apply the foreign_key_constraints config
        DB::purge();
        Schema::dropAllTables();
        $this->artisan('migrate:install');
    }

    public function testRenamingAndChangingColumnsWork(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('name');
            $table->string('age');
        });

        $blueprint = $this->getBlueprint('SQLite', 'users', function ($table) {
            $table->renameColumn('name', 'first_name');
            $table->integer('age')->change();
        });

        $queries = $blueprint->toSql();

        $expected = [
            'alter table "users" rename column "name" to "first_name"',
            'create table "__temp__users" ("first_name" varchar not null, "age" integer not null)',
            'insert into "__temp__users" ("first_name", "age") select "first_name", "age" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
        ];

        $this->assertEquals($expected, $queries);
    }

    public function testRenamingColumnsWorks(): void
    {
        $schema = DB::connection()->getSchemaBuilder();

        $schema->create('test', function (Blueprint $table) {
            $table->string('foo');
            $table->string('baz');
        });

        $schema->table('test', function (Blueprint $table) {
            $table->renameColumn('foo', 'bar');
            $table->renameColumn('baz', 'qux');
        });

        $this->assertFalse($schema->hasColumn('test', 'foo'));
        $this->assertFalse($schema->hasColumn('test', 'baz'));
        $this->assertTrue($schema->hasColumns('test', ['bar', 'qux']));
    }

    public function testNativeColumnModifyingOnPostgreSql(): void
    {
        $blueprint = $this->getBlueprint('Postgres', 'users', function ($table) {
            $table->integer('code')->autoIncrement()->from(10)->comment('my comment')->change();
        });

        $this->assertEquals([
            'alter table "users" '
            . 'alter column "code" type integer, '
            . 'alter column "code" set not null',
            'select setval(pg_get_serial_sequence(\'"users"\', \'code\'), 10, false)',
            'comment on column "users"."code" is \'my comment\'',
        ], $blueprint->toSql());

        $blueprint = $this->getBlueprint('Postgres', 'users', function ($table) {
            $table->char('name', 40)->nullable()->default('easy')->collation('unicode')->change();
        });

        $this->assertEquals([
            'alter table "users" '
            . 'alter column "name" type char(40) collate "unicode", '
            . 'alter column "name" drop not null, '
            . 'alter column "name" set default \'easy\', '
            . 'alter column "name" drop identity if exists',
            'comment on column "users"."name" is NULL',
        ], $blueprint->toSql());

        $blueprint = $this->getBlueprint('Postgres', 'users', function ($table) {
            $table->integer('foo')->generatedAs('expression')->always()->change();
        });

        $this->assertEquals([
            'alter table "users" '
            . 'alter column "foo" type integer, '
            . 'alter column "foo" set not null, '
            . 'alter column "foo" drop default, '
            . 'alter column "foo" drop identity if exists, '
            . 'alter column "foo" add  generated always as identity (expression)',
            'comment on column "users"."foo" is NULL',
        ], $blueprint->toSql());

        $blueprint = $this->getBlueprint('Postgres', 'users', function ($table) {
            $table->geometry('foo', 'point', 1234)->change();
        });

        $this->assertEquals([
            'alter table "users" '
            . 'alter column "foo" type geometry(point,1234), '
            . 'alter column "foo" set not null, '
            . 'alter column "foo" drop default, '
            . 'alter column "foo" drop identity if exists',
            'comment on column "users"."foo" is NULL',
        ], $blueprint->toSql());

        $blueprint = $this->getBlueprint('Postgres', 'users', function ($table) {
            $table->timestamp('added_at', 2)->useCurrent()->storedAs(null)->change();
        });

        $this->assertEquals([
            'alter table "users" '
            . 'alter column "added_at" drop expression if exists, '
            . 'alter column "added_at" type timestamp(2) without time zone, '
            . 'alter column "added_at" set not null, '
            . 'alter column "added_at" set default CURRENT_TIMESTAMP, '
            . 'alter column "added_at" drop identity if exists',
            'comment on column "users"."added_at" is NULL',
        ], $blueprint->toSql());
    }

    public function testChangingColumnWithCollationWorks(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('age');
        });

        $blueprint = $this->getBlueprint('SQLite', 'users', function ($table) {
            $table->integer('age')->collation('RTRIM')->change();
        });

        $blueprint2 = $this->getBlueprint('SQLite', 'users', function ($table) {
            $table->integer('age')->collation('NOCASE')->change();
        });

        $queries = $blueprint->toSql();

        $expected = [
            'create table "__temp__users" ("age" integer not null collate \'RTRIM\')',
            'insert into "__temp__users" ("age") select "age" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
        ];

        $this->assertEquals($expected, $queries);

        $queries = $blueprint2->toSql();

        $expected = [
            'create table "__temp__users" ("age" integer not null collate \'NOCASE\')',
            'insert into "__temp__users" ("age") select "age" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
        ];

        $this->assertEquals($expected, $queries);
    }

    public function testChangingCharColumnsWork(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('name');
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'users', function ($table) {
                $table->text('changed_col')->change();
            })->toSql();
        };

        $expected = [
            'create table "__temp__users" ("name" varchar not null)',
            'insert into "__temp__users" ("name") select "name" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));
    }

    public function testChangingPrimaryAutoincrementColumnsToNonAutoincrementColumnsWork(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->increments('id');
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'users', function ($table) {
                $table->binary('id')->change();
            })->toSql();
        };

        $expected = [
            'create table "__temp__users" ("id" blob not null, primary key ("id"))',
            'insert into "__temp__users" ("id") select "id" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));
    }

    public function testChangingDoubleColumnsWork(): void
    {
        DB::connection()->getSchemaBuilder()->create('products', function ($table) {
            $table->integer('price');
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'products', function ($table) {
                $table->double('price')->change();
            })->toSql();
        };

        $expected = [
            'create table "__temp__products" ("price" double not null)',
            'insert into "__temp__products" ("price") select "price" from "products"',
            'drop table "products"',
            'alter table "__temp__products" rename to "products"',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));
    }

    public function testChangingColumnsWithDefaultWorks(): void
    {
        DB::connection()->getSchemaBuilder()->create('products', function ($table) {
            $table->integer('changed_col');
            $table->timestamp('timestamp_col')->useCurrent();
            $table->integer('integer_col')->default(123);
            $table->string('string_col')->default('value');
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'products', function ($table) {
                $table->text('changed_col')->change();
            })->toSql();
        };

        $expected = [
            'create table "__temp__products" ("changed_col" text not null, "timestamp_col" datetime not null default (CURRENT_TIMESTAMP), "integer_col" integer not null default (\'123\'), "string_col" varchar not null default (\'value\'))',
            'insert into "__temp__products" ("changed_col", "timestamp_col", "integer_col", "string_col") select "changed_col", "timestamp_col", "integer_col", "string_col" from "products"',
            'drop table "products"',
            'alter table "__temp__products" rename to "products"',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));
    }

    public function testRenameIndexWorks(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('name');
            $table->string('age');
        });
        DB::connection()->getSchemaBuilder()->table('users', function ($table) {
            $table->index(['name'], 'index1');
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'users', function ($table) {
                $table->renameIndex('index1', 'index2');
            })->toSql();
        };

        $expected = [
            'drop index "index1"',
            'create index "index2" on "users" ("name")',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));

        $expected = [
            'alter table `users` rename index `index1` to `index2`',
        ];

        $this->assertEquals($expected, $getSql('MySql'));

        $expected = [
            'alter index "index1" rename to "index2"',
        ];

        $this->assertEquals($expected, $getSql('Postgres'));
    }

    public function testRebuildPreservesExpressionPartialOrderedAndCollatedIndexes(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();

        $schema->create('items', function (Blueprint $table) {
            $table->integer('id');
            $table->string('email');
            $table->integer('score');
        });

        $indexSql = 'CREATE UNIQUE INDEX "MixedCase_Index" ON "items" ("email" COLLATE NOCASE DESC) WHERE "score" > 0';
        $connection->statement($indexSql);

        $schema->table('items', function (Blueprint $table) {
            $table->bigInteger('score')->change();
        });

        $this->assertSame($indexSql, $this->indexSql('MixedCase_Index'));
    }

    public function testPublicPartialIndexSurvivesRebuildAndRename(): void
    {
        $schema = DB::connection()->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->integer('account_id');
            $table->dateTime('archived_at')->nullable();
            $table->string('description');
        });

        $schema->table('items', function (Blueprint $table) {
            $table->index(['account_id', 'archived_at'], 'items_active_index')
                ->whereNotNull('archived_at');
            $table->text('description')->change();
        });

        $indexSql = 'CREATE INDEX "items_active_index" on "items" ("account_id", "archived_at") where "archived_at" is not null';

        $this->assertSame($indexSql, $this->indexSql('items_active_index'));
        $this->assertSame([
            'name' => 'items_active_index',
            'columns' => ['account_id', 'archived_at'],
            'key_columns' => ['account_id', 'archived_at'],
            'type' => null,
            'unique' => false,
            'primary' => false,
            'partial' => true,
        ], collect($schema->getIndexes('items'))->firstWhere('name', 'items_active_index'));

        $schema->table('items', function (Blueprint $table) {
            $table->renameIndex('items_active_index', 'items_renamed_active_index');
        });

        $this->assertNull($this->indexSql('items_active_index'));
        $this->assertSame(
            'CREATE INDEX "items_renamed_active_index" on "items" ("account_id", "archived_at") where "archived_at" is not null',
            $this->indexSql('items_renamed_active_index'),
        );
        $this->assertTrue(
            collect($schema->getIndexes('items'))
                ->firstWhere('name', 'items_renamed_active_index')['partial'],
        );
    }

    public function testPublicPartialIndexPredicateFollowsSameBlueprintColumnRename(): void
    {
        $schema = DB::connection()->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->integer('account_id');
            $table->dateTime('archived_at')->nullable();
            $table->string('description');
        });

        $schema->table('items', function (Blueprint $table) {
            $table->index('account_id', 'items_active_index')
                ->whereNotNull('archived_at');
            $table->renameColumn('archived_at', 'archived');
            $table->text('description')->change();
        });

        $this->assertSame(
            'CREATE INDEX "items_active_index" on "items" ("account_id") where "archived" is not null',
            $this->indexSql('items_active_index'),
        );
    }

    public function testLegacyRebuildRejectsNewPartialIndexReferencingDroppedPredicateColumn(): void
    {
        // SQLite versions before 3.35 rebuild tables to drop columns, so force that path on the current runtime.
        $connection = new class(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite', 'database' => ':memory:']) extends SQLiteConnection {
            #[Override]
            public function getServerVersion(): string
            {
                return '3.34.0';
            }
        };
        $schema = $connection->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->integer('account_id');
            $table->dateTime('archived_at')->nullable();
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'Cannot rebuild table [items] because index [items_active_index] references a dropped column.',
        );

        $schema->table('items', function (Blueprint $table) {
            $table->index('account_id', 'items_active_index')
                ->whereNotNull('archived_at');
            $table->dropColumn('archived_at');
        });
    }

    public function testRebuildQualifiesReplayedIndexesForAnAttachedSchema(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement("attach database ':memory:' as tenant");

        try {
            $schema->create('tenant.items', function (Blueprint $table) {
                $table->integer('id');
                $table->string('email');
            });
            $connection->statement(
                'CREATE INDEX tenant."Tenant_Items_Email" ON "items" ("email" COLLATE NOCASE DESC)'
            );

            $schema->table('tenant.items', function (Blueprint $table) {
                $table->text('email')->change();
            });

            $this->assertSame(
                'CREATE INDEX "Tenant_Items_Email" ON "items" ("email" COLLATE NOCASE DESC)',
                $connection->scalar(
                    "select sql from tenant.sqlite_schema where type = 'index' and name = 'Tenant_Items_Email'"
                )
            );
        } finally {
            $connection->statement('detach database tenant');
        }
    }

    public function testColumnRenameUpdatesOnlyExactIndexAndForeignKeyColumns(): void
    {
        $schema = DB::connection()->getSchemaBuilder();

        $schema->create('parents', function (Blueprint $table) {
            $table->integer('id')->primary();
        });
        $schema->create('children', function (Blueprint $table) {
            $table->integer('id');
            $table->integer('user_id');
            $table->string('name');
            $table->index('id', 'children_id_index');
            $table->index('user_id', 'children_user_id_index');
            $table->foreign('user_id')->references('id')->on('parents');
        });

        $schema->table('children', function (Blueprint $table) {
            $table->renameColumn('ID', 'uuid');
            $table->text('name')->change();
        });

        $this->assertTrue($schema->hasIndex('children', ['uuid']));
        $this->assertTrue($schema->hasIndex('children', ['user_id']));
        $this->assertSame(
            ['user_id'],
            $schema->getForeignKeys('children')[0]['columns'],
        );
        $this->assertSame(['id'], $schema->getForeignKeys('children')[0]['foreign_columns']);
    }

    public function testColumnChangesDropsAndIndexGuardsUseNativeCaseMatching(): void
    {
        DB::statement('CREATE TABLE cased_columns (id INTEGER PRIMARY KEY, note VARCHAR, obsolete TEXT)');
        Schema::table('cased_columns', function (Blueprint $table): void {
            $table->index('ID', 'cased_index');
            $table->dropColumn('OBSOLETE');
            $table->text('NOTE')->nullable()->change();
        });

        $this->assertSame(['id', 'note'], Schema::getColumnListing('cased_columns'));
        $this->assertSame('text', Schema::getColumnType('cased_columns', 'note'));
        $this->assertTrue(Schema::hasIndex('cased_columns', ['id']));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRebuildPreservesImplicitForeignKeyTargets(bool $parentExists): void
    {
        if ($parentExists) {
            DB::statement('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        }
        DB::statement('CREATE TABLE children (parent_id INTEGER REFERENCES parents, note VARCHAR)');
        Schema::table('children', function (Blueprint $table): void {
            $table->text('note')->nullable()->change();
        });

        $this->assertNull(DB::select('PRAGMA foreign_key_list(children)')[0]->to);
        if (! $parentExists) {
            DB::statement('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        }
        $this->assertSame(['id'], Schema::getForeignKeys('children')[0]['foreign_columns']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSelfReferenceRenamePreservesPrefixedQualifiedIdentity(bool $existing): void
    {
        $connection = DB::connection();
        $reference = $existing ? ' REFERENCES PRE_NODES(ID)' : '';
        $connection->statement("CREATE TABLE pre_nodes (id INTEGER PRIMARY KEY, parent_id INTEGER{$reference}, note VARCHAR)");
        $prefix = $connection->getTablePrefix();
        $connection->setTablePrefix('pre_');

        try {
            Schema::table('main.nodes', function (Blueprint $table) use ($existing): void {
                if (! $existing) {
                    $table->foreign('parent_id')->references('ID')->on('nodes');
                }
                $table->renameColumn('id', 'key');
                $table->text('note')->nullable()->change();
            });

            $this->assertSame('key', $connection->select('PRAGMA foreign_key_list(pre_nodes)')[0]->to);
            $connection->statement('PRAGMA foreign_keys = ON');
            $connection->statement('INSERT INTO pre_nodes (key, parent_id) VALUES (1, NULL), (2, 1)');
            $this->assertSame(2, $connection->scalar('SELECT count(*) FROM pre_nodes'));

            Schema::table('main.nodes', function (Blueprint $table): void {
                $table->dropForeign(['PARENT_ID']);
            });
            $this->assertSame([], Schema::getForeignKeys('main.nodes'));
        } finally {
            $connection->setTablePrefix($prefix);
            $connection->statement('PRAGMA foreign_keys = OFF');
        }
    }

    #[DataProvider('primaryKeyForms')]
    public function testRebuildPreservesPrimaryKeyAllocation(string $definition, string $options, bool $automatic, ?int $initialId, bool $declared, bool $empty): void
    {
        DB::statement("CREATE TABLE rowid_facts (id {$definition}, note VARCHAR DEFAULT 'autoincrement', \"autoincrement\" TEXT /* autoincrement */){$options}");
        DB::table('rowid_facts')->insert(['id' => $initialId, 'note' => 'kept']);
        if ($automatic) {
            DB::table('rowid_facts')->insert(['id' => 2, 'note' => 'deleted']);
            DB::table('rowid_facts')->where('id', 2)->delete();
        }
        if ($empty) {
            DB::table('rowid_facts')->delete();
        }
        $this->assertSame($automatic, Schema::getColumn('rowid_facts', 'id')['auto_increment']);

        Schema::table('rowid_facts', function (Blueprint $table): void {
            $table->text('note')->nullable()->change();
        });

        $this->assertSame($automatic, Schema::getColumn('rowid_facts', 'id')['auto_increment']);
        $this->assertSame($empty ? [] : [$initialId], DB::table('rowid_facts')->pluck('id')->all());
        if ($automatic) {
            $this->assertSame($declared ? 3 : 2, DB::table('rowid_facts')->insertGetId(['note' => 'next']));
        }
        if ($options !== '') {
            $this->assertStringContainsString('without rowid', strtolower(DB::scalar("SELECT sql FROM sqlite_master WHERE name = 'rowid_facts'")));
        }
    }

    /**
     * Provide distinct native primary-key forms and empty AUTOINCREMENT history.
     */
    public static function primaryKeyForms(): array
    {
        return [
            'plain alias' => ['INTEGER PRIMARY KEY', '', true, 1, false, false],
            'autoincrement' => ['INTEGER PRIMARY KEY AUTOINCREMENT', '', true, 1, true, false],
            'empty autoincrement' => ['INTEGER PRIMARY KEY AUTOINCREMENT', '', true, 1, true, true],
            'inline descending' => ['INTEGER PRIMARY KEY DESC', '', false, null, false, false],
            'without rowid' => ['INTEGER PRIMARY KEY', ' WITHOUT ROWID', false, 1, false, false],
        ];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAutoIncrementChangeInAPrefixedAttachedTable(bool $declared): void
    {
        $connection = DB::connection();
        $prefix = $connection->getTablePrefix();
        $connection->statement("ATTACH DATABASE ':memory:' AS audit");
        $connection->setTablePrefix('pre_');

        try {
            $connection->statement('CREATE TABLE audit.PRE_IDS (id INTEGER PRIMARY KEY' . ($declared ? ' AUTOINCREMENT' : '') . ', note TEXT)');
            $connection->statement("INSERT INTO audit.PRE_IDS VALUES (7, 'kept'), (8, 'deleted')");
            $connection->statement('DELETE FROM audit.PRE_IDS WHERE id = 8');
            $this->assertTrue(Schema::hasTable('audit.ids'));
            Schema::table('audit.ids', function (Blueprint $table): void {
                $table->integer('id')->autoIncrement()->change();
            });

            $this->assertSame($declared ? 9 : 8, $connection->table('audit.ids')->insertGetId(['note' => 'next']));
        } finally {
            $connection->setTablePrefix($prefix);
            $connection->statement('DETACH DATABASE audit');
        }
    }

    public function testRebuildReemitsInlineUniqueConstraints(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (id integer, email varchar not null unique, name varchar not null)'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $connection->statement("insert into contacts (id, email, name) values (1, 'one@example.com', 'One')");

        try {
            $connection->statement("insert into contacts (id, email, name) values (2, 'one@example.com', 'Two')");
            $this->fail('Expected the rebuilt unique constraint to reject a duplicate value.');
        } catch (QueryException) {
        }
    }

    public function testRebuildPreservesUniqueConstraintCollation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text, name varchar, unique (email collate nocase))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $connection->statement("insert into contacts (email, name) values ('A', 'One')");

        try {
            $connection->statement("insert into contacts (email, name) values ('a', 'Two')");
            $this->fail('Expected the rebuilt collated unique constraint to reject a duplicate value.');
        } catch (QueryException) {
        }
    }

    public function testRebuildPreservesUniqueConstraintSortOrder(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text, name varchar, unique (email desc))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $this->assertSame(
            1,
            (int) $connection->scalar(
                'select "desc" from pragma_index_xinfo(\'sqlite_autoindex_contacts_1\') where "key" = 1'
            ),
        );
    }

    public function testRebuildPreservesUniqueConstraintInheritedColumnCollation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text collate nocase, name varchar, unique (email))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $connection->statement("insert into contacts (email, name) values ('A', 'One')");

        try {
            $connection->statement("insert into contacts (email, name) values ('a', 'Two')");
            $this->fail('Expected the rebuilt inherited collation to reject a duplicate value.');
        } catch (QueryException) {
        }
    }

    public function testRebuildPreservesExplicitBinaryUniqueConstraintCollation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text collate nocase, name varchar, unique (email collate binary))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $connection->statement("insert into contacts (email, name) values ('A', 'One')");
        $connection->statement("insert into contacts (email, name) values ('a', 'Two')");

        $this->assertSame(2, $connection->table('contacts')->count());
    }

    public function testRebuildPreservesPrimaryKeyCollationAndSortOrder(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text, name varchar, primary key (email collate nocase desc))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $this->assertSame(
            1,
            (int) $connection->scalar(
                'select "desc" from pragma_index_xinfo(\'sqlite_autoindex_contacts_1\') where "key" = 1'
            ),
        );

        $connection->statement("insert into contacts (email, name) values ('A', 'One')");

        try {
            $connection->statement("insert into contacts (email, name) values ('a', 'Two')");
            $this->fail('Expected the rebuilt collated primary key to reject a duplicate value.');
        } catch (QueryException) {
        }
    }

    public function testRebuildPreservesExplicitBinaryPrimaryKeyCollation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text collate nocase, name varchar, primary key (email collate binary))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $connection->statement("insert into contacts (email, name) values ('A', 'One')");
        $connection->statement("insert into contacts (email, name) values ('a', 'Two')");

        $this->assertSame(2, $connection->table('contacts')->count());
    }

    public function testRebuildPreservesCommaBearingColumnNames(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts ("email,address" text, name varchar, unique ("email,address"))'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $connection->statement(
            'insert into contacts ("email,address", name) values (\'one@example.com\', \'One\')'
        );

        try {
            $connection->statement(
                'insert into contacts ("email,address", name) values (\'one@example.com\', \'Two\')'
            );
            $this->fail('Expected the rebuilt comma-bearing unique constraint to reject a duplicate value.');
        } catch (QueryException) {
        }
    }

    public function testRebuildPreservesWithoutRowid(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text primary key, name varchar) without rowid'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $tableSql = $connection->scalar(
            "select sql from sqlite_master where type = 'table' and name = 'contacts'"
        );
        $this->assertIsString($tableSql);
        $this->assertMatchesRegularExpression('/\bwithout\s+rowid\s*$/i', $tableSql);

        try {
            $connection->statement("insert into contacts (email, name) values (null, 'One')");
            $this->fail('Expected the rebuilt WITHOUT ROWID primary key to reject null.');
        } catch (QueryException) {
        }
    }

    #[RequiresDatabase('sqlite', '>=3.37.0')]
    public function testRebuildPreservesStrictTables(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (score integer, name text) strict'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $this->assertSame(
            1,
            (int) $connection->scalar("select strict from pragma_table_list where name = 'contacts'"),
        );

        try {
            $connection->statement("insert into contacts (score, name) values ('not an integer', 'One')");
            $this->fail('Expected the rebuilt STRICT table to reject an invalid integer.');
        } catch (QueryException) {
        }
    }

    public function testRebuildRejectsCheckConstraintsBeforeMutation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table CONTACTS (score integer check (score > 0), name varchar)'
        );
        $exception = null;

        try {
            $schema->table('contacts', function (Blueprint $table) {
                $table->text('name')->change();
            });
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        if ($exception === null) {
            $this->fail('Expected the CHECK constraint to prevent the rebuild.');
        }

        $this->assertStringContainsString('CHECK constraint', $exception->getMessage());
        $this->assertSame('varchar', $schema->getColumnType('contacts', 'name'));

        try {
            $connection->statement("insert into contacts (score, name) values (-1, 'One')");
            $this->fail('Expected the original CHECK constraint to remain enforced.');
        } catch (QueryException) {
        }
    }

    public function testRebuildRejectsBehaviorChangingConflictClausesBeforeMutation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email text unique on conflict replace, name varchar)'
        );
        $exception = null;

        try {
            $schema->table('contacts', function (Blueprint $table) {
                $table->text('name')->change();
            });
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        if ($exception === null) {
            $this->fail('Expected the conflict clause to prevent the rebuild.');
        }

        $this->assertStringContainsString('ON CONFLICT clause', $exception->getMessage());
        $this->assertSame('varchar', $schema->getColumnType('contacts', 'name'));
        $connection->statement("insert into contacts (email, name) values ('one@example.com', 'One')");
        $connection->statement("insert into contacts (email, name) values ('one@example.com', 'Two')");
        $this->assertSame('Two', $connection->table('contacts')->value('name'));
    }

    public function testRebuildRejectsDeferredForeignKeysBeforeMutation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement('create table parents (id integer primary key)');
        $connection->statement(
            'create table contacts (parent_id integer references parents (id) deferrable initially deferred, name varchar)'
        );
        $exception = null;

        try {
            $schema->table('contacts', function (Blueprint $table) {
                $table->text('name')->change();
            });
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        if ($exception === null) {
            $this->fail('Expected the deferred foreign key to prevent the rebuild.');
        }

        $this->assertStringContainsString('DEFERRABLE INITIALLY DEFERRED clause', $exception->getMessage());
        $this->assertSame('varchar', $schema->getColumnType('contacts', 'name'));
    }

    public function testRebuildAllowsBehaviorEquivalentConflictAndForeignKeyClauses(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement('create table parents (id integer primary key)');
        $connection->statement(
            'create table abort_contacts (email text unique on conflict abort, name varchar)'
        );
        $connection->statement(
            'create table immediate_contacts (parent_id integer references parents (id) deferrable initially immediate, name varchar)'
        );
        $connection->statement(
            'create table nondeferrable_contacts (parent_id integer references parents (id) not deferrable initially deferred, name varchar)'
        );

        foreach (['abort_contacts', 'immediate_contacts', 'nondeferrable_contacts'] as $table) {
            $schema->table($table, function (Blueprint $blueprint) {
                $blueprint->text('name')->change();
            });

            $this->assertSame('text', $schema->getColumnType($table, 'name'));
        }
    }

    public function testRebuildIgnoresGuardTokensInsideQuotedAndCommentedText(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(<<<'SQL'
create table contacts (
    "deferrable" text default 'on conflict replace',
    note text default 'check(',
    name varchar /* check (ignored) */
)
SQL);

        $schema->table('contacts', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $this->assertSame('text', $schema->getColumnType('contacts', 'name'));
    }

    public function testFailedLateStatementRollsBackTheCompleteRebuild(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();

        $schema->create('users', function (Blueprint $table) {
            $table->integer('id');
            $table->string('name');
        });
        $connection->table('users')->insert(['id' => 1, 'name' => 'Taylor']);

        try {
            $schema->table('users', function (Blueprint $table) {
                $table->text('name')->change();
                $table->rawIndex('(', 'invalid_index');
            });
            $this->fail('Expected the invalid index to fail.');
        } catch (QueryException) {
        }

        $this->assertSame(['id', 'name'], $schema->getColumnListing('users'));
        $this->assertSame(
            ['id' => 1, 'name' => 'Taylor'],
            (array) $connection->table('users')->first(),
        );
    }

    public function testRebuildPreservesDisabledForeignKeyState(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('users', function (Blueprint $table) {
            $table->integer('id');
            $table->string('name');
        });

        $schema->table('users', function (Blueprint $table) {
            $table->text('name')->change();
        });

        $this->assertSame(0, (int) $connection->scalar('pragma foreign_keys'));
    }

    public function testAddingACompositeForeignKeyPreservesEnabledStateIndexesAndRows(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('parents', function (Blueprint $table) {
            $table->integer('tenant_id');
            $table->integer('id');
            $table->unique(['tenant_id', 'id']);
        });
        $schema->create('children', function (Blueprint $table) {
            $table->integer('tenant_id');
            $table->integer('parent_id');
            $table->string('name');
            $table->index(['tenant_id', 'parent_id'], 'children_parent_index');
        });
        $connection->table('parents')->insert(['tenant_id' => 1, 'id' => 10]);
        $connection->table('children')->insert([
            'tenant_id' => 1,
            'parent_id' => 10,
            'name' => 'Taylor',
        ]);
        $schema->enableForeignKeyConstraints();

        $schema->table('children', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'parent_id'])
                ->references(['tenant_id', 'id'])
                ->on('parents');
        });

        $foreignKey = $schema->getForeignKeys('children')[0];

        $this->assertSame(1, (int) $connection->scalar('pragma foreign_keys'));
        $this->assertSame(['tenant_id', 'parent_id'], $foreignKey['columns']);
        $this->assertSame(['tenant_id', 'id'], $foreignKey['foreign_columns']);
        $this->assertSame('parents', $foreignKey['foreign_table']);
        $this->assertTrue($schema->hasIndex('children', 'children_parent_index'));
        $this->assertSame('Taylor', $connection->table('children')->value('name'));
    }

    public function testEmptyRebuildUsesASavepointInsideATransactionWithForeignKeysEnabled(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('users', function (Blueprint $table) {
            $table->integer('id');
            $table->string('name');
        });
        $schema->enableForeignKeyConstraints();

        $connection->transaction(function () use ($connection, $schema) {
            $schema->table('users', function (Blueprint $table) {
                $table->text('name')->change();
            });

            $this->assertSame(1, $connection->transactionLevel());
            $this->assertSame('text', $schema->getColumnType('users', 'name'));
        });

        $this->assertSame(1, (int) $connection->scalar('pragma foreign_keys'));
    }

    public function testPopulatedRebuildFailsBeforeMutationInsideATransactionWithForeignKeysEnabled(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('users', function (Blueprint $table) {
            $table->integer('id');
            $table->string('name');
        });
        $connection->table('users')->insert(['id' => 1, 'name' => 'Taylor']);
        $schema->enableForeignKeyConstraints();

        try {
            $connection->transaction(function () use ($schema) {
                $schema->table('users', function (Blueprint $table) {
                    $table->text('name')->change();
                });
            });
            $this->fail('Expected the populated rebuild to fail before mutation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('populated table [users]', $exception->getMessage());
        }

        $this->assertSame(1, (int) $connection->scalar('pragma foreign_keys'));
        $this->assertSame('varchar', $schema->getColumnType('users', 'name'));
        $this->assertSame('Taylor', $connection->table('users')->value('name'));
    }

    public function testRenameIndexPreservesItsStoredDefinitionAndPhysicalCase(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->string('email');
            $table->integer('score');
        });
        $connection->statement(
            'CREATE UNIQUE INDEX "MixedCase_Index" ON "items" ("email" COLLATE NOCASE DESC) WHERE "score" > 0'
        );

        $schema->table('items', function (Blueprint $table) {
            $table->renameIndex('mixedcase_index', 'Renamed_Index');
        });

        $this->assertSame(
            'CREATE UNIQUE INDEX "Renamed_Index" ON "items" ("email" COLLATE NOCASE DESC) WHERE "score" > 0',
            $this->indexSql('Renamed_Index'),
        );
    }

    public function testRenameIndexPreservesExplicitBinaryCollation(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement('create table contacts (email text collate nocase, name varchar)');
        $connection->statement('create unique index contacts_email_unique on contacts (email collate binary)');

        $schema->table('contacts', function (Blueprint $table) {
            $table->renameIndex('contacts_email_unique', 'renamed_email_unique');
        });

        $connection->statement("insert into contacts (email, name) values ('A', 'One')");
        $connection->statement("insert into contacts (email, name) values ('a', 'Two')");

        $this->assertSame(2, $connection->table('contacts')->count());
    }

    public function testRenameIndexRejectsConstraintBackedIndexesBeforeExecution(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement('create table contacts (email varchar not null unique, name varchar not null)');

        try {
            $schema->table('contacts', function (Blueprint $table) {
                $table->renameIndex('SQLITE_AUTOINDEX_CONTACTS_1', 'renamed_unique');
            });
            $this->fail('Expected the constraint-backed index rename to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('backs a unique constraint', $exception->getMessage());
        }

        $this->assertTrue($schema->hasIndex('contacts', ['email'], 'unique'));
    }

    public function testRichIndexRejectsStaleReplayWhenRenamePrecedesRebuild(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->string('name');
            $table->string('email');
            $table->integer('score');
        });
        $connection->statement('CREATE INDEX "EmailExpr" ON "items" (lower("email"))');
        $connection->table('items')->insert(['name' => 'Taylor', 'email' => 'taylor@example.com', 'score' => 1]);

        try {
            $schema->table('items', function (Blueprint $table) {
                $table->renameColumn('name', 'label');
                $table->bigInteger('score')->change();
            });
            $this->fail('Expected the stale rich-index replay to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('EmailExpr', $exception->getMessage());
            $this->assertStringContainsString('Move the rename after', $exception->getMessage());
        }

        $this->assertSame(['name', 'email', 'score'], $schema->getColumnListing('items'));
        $this->assertSame('CREATE INDEX "EmailExpr" ON "items" (lower("email"))', $this->indexSql('EmailExpr'));
        $this->assertSame('Taylor', $connection->table('items')->value('name'));
    }

    public function testRichIndexUsesNativeRewriteWhenRenameFollowsRebuild(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->string('name');
            $table->integer('score');
        });
        $connection->statement('CREATE INDEX "NameExpr" ON "items" (lower("name"))');

        $schema->table('items', function (Blueprint $table) {
            $table->bigInteger('score')->change();
            $table->renameColumn('name', 'label');
        });

        $this->assertSame(['label', 'score'], $schema->getColumnListing('items'));
        $this->assertSame('CREATE INDEX "NameExpr" ON "items" (lower("label"))', $this->indexSql('NameExpr'));
    }

    public function testRenamedUniqueConstraintIsReemittedInline(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $connection->statement(
            'create table contacts (email varchar not null unique, name varchar not null)'
        );

        $schema->table('contacts', function (Blueprint $table) {
            $table->renameColumn('email', 'address');
            $table->text('name')->change();
        });

        $connection->table('contacts')->insert(['address' => 'one@example.com', 'name' => 'One']);

        try {
            $connection->table('contacts')->insert(['address' => 'one@example.com', 'name' => 'Two']);
            $this->fail('Expected the rebuilt unique constraint to reject a duplicate value.');
        } catch (QueryException) {
        }
    }

    public function testSQLiteDoubleQuotedStringFallbackChangesUniqueIndexSemantics(): void
    {
        $connection = DB::connection();

        $connection->statement('create table dqs_probe (label varchar not null)');

        try {
            $connection->statement(
                'create index dqs_probe_index on dqs_probe ("missing") where "gone" is not null'
            );
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'no such column:')) {
                throw $exception;
            }

            $this->markTestSkipped('SQLite double-quoted string fallback is disabled for DDL.');
        } finally {
            $connection->statement('drop table dqs_probe');
        }

        $connection->statement('create table expression_case (label varchar not null, active integer not null)');
        $connection->statement(
            'create unique index expression_case_unique on expression_case ("name") where "active" = 1'
        );
        $connection->table('expression_case')->insert(['label' => 'First', 'active' => 1]);

        try {
            $connection->table('expression_case')->insert(['label' => 'Second', 'active' => 1]);
            $this->fail('Expected the constant-expression unique index to admit only one matching row.');
        } catch (QueryException) {
        }

        $connection->statement('create table predicate_case (name varchar not null, active integer not null)');
        $connection->statement(
            'create unique index predicate_case_unique on predicate_case ("name") where "gone" is not null'
        );
        $connection->table('predicate_case')->insert(['name' => 'Taylor', 'active' => 0]);

        try {
            $connection->table('predicate_case')->insert(['name' => 'Taylor', 'active' => 0]);
            $this->fail('Expected the degraded partial predicate to reject the duplicate value.');
        } catch (QueryException) {
        }

        $this->assertSame(-2, (int) $connection->scalar(
            'select cid from pragma_index_xinfo("expression_case_unique") where key = 1'
        ));
    }

    public function testNativeDropRejectsRichIndexDependencies(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();

        foreach (['expression', 'predicate'] as $case) {
            $table = $case . '_case';
            $schema->create($table, function (Blueprint $table) {
                $table->string('name');
                $table->string('note');
                $table->integer('score');
            });
            $connection->statement(match ($case) {
                'expression' => 'create index expression_index on expression_case (lower("note"))',
                'predicate' => 'create index predicate_index on predicate_case ("name") where "note" is not null',
            });

            try {
                $schema->table($table, function (Blueprint $table) {
                    $table->dropColumn('note');
                    $table->bigInteger('score')->change();
                });
                $this->fail("Expected SQLite to reject the dependent {$case} index.");
            } catch (QueryException) {
            }

            $this->assertSame(['name', 'note', 'score'], $schema->getColumnListing($table));
        }
    }

    public function testNativeDropAllowsAnUnrelatedRichIndexInEitherCommandOrder(): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();

        foreach (['drop_first', 'rebuild_first'] as $case) {
            $schema->create($case, function (Blueprint $table) {
                $table->string('name');
                $table->string('note');
                $table->integer('score');
            });
            $index = $case . '_name_expression';
            $indexSql = "CREATE INDEX \"{$index}\" ON \"{$case}\" (lower(\"name\"))";
            $connection->statement($indexSql);

            $schema->table($case, function (Blueprint $table) use ($case) {
                if ($case === 'drop_first') {
                    $table->dropColumn('note');
                    $table->bigInteger('score')->change();
                } else {
                    $table->bigInteger('score')->change();
                    $table->dropColumn('note');
                }
            });

            $this->assertSame(['name', 'score'], $schema->getColumnListing($case));
            $this->assertSame($indexSql, $this->indexSql($index));
        }
    }

    #[DataProvider('rawIndexExpressionProvider')]
    public function testNewRawIndexBeforeRenameFailsWithoutATypeError(bool $useContractExpression): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->string('name');
            $table->string('email');
            $table->integer('score');
        });

        try {
            $schema->table('items', function (Blueprint $table) use ($useContractExpression): void {
                if ($useContractExpression) {
                    $table->index([new class implements Expression {
                        public function getValue(Grammar $grammar): string
                        {
                            return 'lower("email")';
                        }
                    }], 'email_expression');
                } else {
                    $table->rawIndex('lower("email")', 'email_expression');
                }
                $table->renameColumn('name', 'label');
                $table->bigInteger('score')->change();
            });
            $this->fail('Expected the raw index replay to fail safely.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('email_expression', $exception->getMessage());
        }

        $this->assertSame(['name', 'email', 'score'], $schema->getColumnListing('items'));
        $this->assertNull($this->indexSql('email_expression'));
    }

    /**
     * Provide concrete and contract-only index expression paths.
     */
    public static function rawIndexExpressionProvider(): array
    {
        return ['concrete' => [false], 'contract' => [true]];
    }

    public function testAddUniqueIndexWithoutNameWorks(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('name')->nullable();
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'users', function ($table) {
                $table->string('name')->nullable()->unique()->change();
            })->toSql();
        };

        $expected = [
            'alter table `users` modify `name` varchar(255) null',
            'alter table `users` add unique `users_name_unique`(`name`)',
        ];

        $this->assertEquals($expected, $getSql('MySql'));

        $expected = [
            'alter table "users" alter column "name" type varchar(255), alter column "name" drop not null, alter column "name" drop default, alter column "name" drop identity if exists',
            'alter table "users" add constraint "users_name_unique" unique ("name")',
            'comment on column "users"."name" is NULL',
        ];

        $this->assertEquals($expected, $getSql('Postgres'));

        $expected = [
            'create table "__temp__users" ("name" varchar)',
            'insert into "__temp__users" ("name") select "name" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
            'create unique index "users_name_unique" on "users" ("name")',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));
    }

    public function testAddUniqueIndexWithNameWorks(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('name')->nullable();
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'users', function ($table) {
                $table->unsignedInteger('name')->nullable()->unique('index1')->change();
            })->toSql();
        };

        $expected = [
            'alter table `users` modify `name` int unsigned null',
            'alter table `users` add unique `index1`(`name`)',
        ];

        $this->assertEquals($expected, $getSql('MySql'));

        $expected = [
            'alter table "users" alter column "name" type integer, alter column "name" drop not null, alter column "name" drop default, alter column "name" drop identity if exists',
            'alter table "users" add constraint "index1" unique ("name")',
            'comment on column "users"."name" is NULL',
        ];

        $this->assertEquals($expected, $getSql('Postgres'));

        $expected = [
            'create table "__temp__users" ("name" integer)',
            'insert into "__temp__users" ("name") select "name" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
            'create unique index "index1" on "users" ("name")',
        ];

        $this->assertEquals($expected, $getSql('SQLite'));
    }

    public function testAddingPrimaryAndUniqueIndexesUsesOneSqliteRebuild(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function (Blueprint $table): void {
            $table->string('name')->nullable();
        });

        $blueprint = $this->getBlueprint('SQLite', 'users', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('email')->unique();
            $table->text('name')->nullable()->change();
        });

        $this->assertSame([
            'alter table "users" add column "key" varchar not null',
            'alter table "users" add column "email" varchar not null',
            'create table "__temp__users" ("name" text, "key" varchar not null, "email" varchar not null, primary key ("key"))',
            'insert into "__temp__users" ("name", "key", "email") select "name", "key", "email" from "users"',
            'drop table "users"',
            'alter table "__temp__users" rename to "users"',
            'create unique index "users_email_unique" on "users" ("email")',
        ], $blueprint->toSql());
    }

    public function testAddColumnNamedCreateWorks(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->string('name');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('create')->nullable();
        });

        $this->assertTrue(Schema::hasColumn('users', 'create'));
    }

    public function testDropIndexOnColumnChangeWorks(): void
    {
        DB::connection()->getSchemaBuilder()->create('users', function ($table) {
            $table->string('name')->nullable();
        });

        $getSql = function ($grammar) {
            return $this->getBlueprint($grammar, 'users', function ($table) {
                $table->string('name')->nullable()->unique(false)->change();
            })->toSql();
        };

        $this->assertContains(
            'alter table `users` drop index `users_name_unique`',
            $getSql('MySql'),
        );

        $this->assertContains(
            'alter table "users" drop constraint "users_name_unique"',
            $getSql('Postgres'),
        );

        $this->assertContains(
            'drop index "users_name_unique"',
            $getSql('SQLite'),
        );
    }

    public function testItDoesNotSetPrecisionHigherThanSupportedWhenRenamingTimestamps(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->timestamp('created_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('created_at', 'new_created_at');
        });

        $this->assertSame(['new_created_at'], Schema::getColumnListing('users'));
    }

    public function testItEnsuresDroppingForeignKeyIsAvailable(): void
    {
        $this->expectExceptionObject(new RuntimeException('This database driver does not support dropping foreign keys by name.'));

        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign('something');
        });
    }

    public function testPretendRebuildPreviewsExistingTableWithoutMutatingSchemaOrForeignKeyState(): void
    {
        $connection = DB::connection();
        Schema::enableForeignKeyConstraints();

        try {
            Schema::create('tenants', function (Blueprint $table): void {
                $table->string('id')->primary();
            });
            Schema::create('assignments', function (Blueprint $table): void {
                $table->string('tenant_id');
                $table->unsignedBigInteger('role_id');
                $table->unsignedBigInteger('model_id');
                $table->primary(['tenant_id', 'role_id', 'model_id']);
                $table->index('role_id', 'assignments_existing_role_idx');
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            });

            $connection->table('tenants')->insert(['id' => 'tenant-a']);
            $connection->table('assignments')->insert([
                'tenant_id' => 'tenant-a',
                'role_id' => 1,
                'model_id' => 10,
            ]);

            $queries = $connection->pretend(static function (): void {
                Schema::table('assignments', static function (Blueprint $table): void {
                    $table->unsignedBigInteger('team_id')->default(0);
                    $table->index(['tenant_id', 'model_id'], 'assignments_tenant_model_idx');
                    $table->dropPrimary();
                    $table->primary(['tenant_id', 'team_id', 'role_id', 'model_id']);
                });
            });

            $sql = array_column($queries, 'query');

            $this->assertContains('pragma foreign_keys = 0', $sql);
            $this->assertContains('pragma foreign_keys = 1', $sql);
            $this->assertContains('drop table "assignments"', $sql);
            $this->assertContains('alter table "__temp__assignments" rename to "assignments"', $sql);
            $this->assertContains('create index "assignments_existing_role_idx" on "assignments" ("role_id")', $sql);
            $this->assertContains('create index "assignments_tenant_model_idx" on "assignments" ("tenant_id", "model_id")', $sql);

            $createTemp = array_find(
                $sql,
                static fn (string $statement): bool => str_starts_with($statement, 'create table "__temp__assignments"'),
            );
            $this->assertNotNull($createTemp);
            $this->assertStringContainsString('"tenant_id" varchar not null', $createTemp);
            $this->assertStringContainsString('"role_id" integer not null', $createTemp);
            $this->assertStringContainsString('"model_id" integer not null', $createTemp);
            $this->assertStringContainsString('"team_id" integer not null default \'0\'', $createTemp);
            $this->assertStringContainsString('foreign key("tenant_id") references "tenants"("id") on delete cascade', $createTemp);
            $this->assertStringContainsString('primary key ("tenant_id", "team_id", "role_id", "model_id")', $createTemp);

            $this->assertFalse(Schema::hasColumn('assignments', 'team_id'));
            $this->assertTrue(Schema::hasIndex('assignments', 'assignments_existing_role_idx'));
            $this->assertFalse(Schema::hasIndex('assignments', 'assignments_tenant_model_idx'));
            $this->assertSame(1, $connection->table('assignments')->count());
            $this->assertSame(1, (int) $connection->scalar('pragma foreign_keys', [], false));
        } finally {
            Schema::disableForeignKeyConstraints();
        }
    }

    public function testPretendRebuildOnMissingTableEmitsDiagnosticAndKeepsPreviewUsable(): void
    {
        $connection = DB::connection();

        $queries = $connection->pretend(static function (): void {
            Schema::create('pending_items', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('parent_id');
            });

            Schema::table('pending_items', static function (Blueprint $table): void {
                $table->foreign('parent_id')->references('id')->on('parents');
            });

            Schema::create('later_items', static function (Blueprint $table): void {
                $table->id();
            });
        });

        $sql = array_column($queries, 'query');

        $this->assertTrue(array_any(
            $sql,
            static fn (string $statement): bool => str_starts_with($statement, 'create table "pending_items"'),
        ));
        $this->assertContains(
            '-- SQLite cannot preview table rebuild for [pending_items] because the table does not exist yet.',
            $sql,
        );
        $this->assertTrue(array_any(
            $sql,
            static fn (string $statement): bool => str_starts_with($statement, 'create table "later_items"'),
        ));
        $this->assertFalse(Schema::hasTable('pending_items'));
        $this->assertFalse(Schema::hasTable('later_items'));

        $this->expectException(QueryException::class);

        Schema::table('pending_items', static function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('parents');
        });
    }

    public function testPretendRenameIndexPreviewsExistingAndMissingIndexes(): void
    {
        $connection = DB::connection();

        Schema::create('articles', static function (Blueprint $table): void {
            $table->string('slug');
            $table->index('slug', 'articles_slug_idx');
        });

        $queries = $connection->pretend(static function (): void {
            Schema::table('articles', static function (Blueprint $table): void {
                $table->renameIndex('articles_slug_idx', 'articles_slug_new_idx');
                $table->renameIndex('articles_missing_idx', 'articles_other_idx');
            });
        });

        $sql = array_column($queries, 'query');

        $this->assertContains('drop index "articles_slug_idx"', $sql);
        $this->assertContains('create index "articles_slug_new_idx" on "articles" ("slug")', $sql);
        $this->assertContains(
            '-- SQLite cannot preview renaming index [articles_missing_idx] on [articles] because the index does not exist yet.',
            $sql,
        );
        $this->assertTrue(Schema::hasIndex('articles', 'articles_slug_idx'));
        $this->assertFalse(Schema::hasIndex('articles', 'articles_slug_new_idx'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Index [articles_missing_idx] does not exist.');

        Schema::table('articles', static function (Blueprint $table): void {
            $table->renameIndex('articles_missing_idx', 'articles_other_idx');
        });
    }

    public function testNestedPretendPreservesOuterPreviewAndBlocksLiveWrites(): void
    {
        $connection = DB::connection();

        Schema::create('articles', static function (Blueprint $table): void {
            $table->string('slug');
        });
        $connection->table('articles')->insert(['slug' => 'original']);

        $innerQueries = [];
        $failure = new RuntimeException('inner preview failed');
        $caught = null;

        $outerQueries = $connection->pretend(function () use ($connection, &$innerQueries, $failure, &$caught): void {
            Schema::table('articles', static function (Blueprint $table): void {
                $table->string('before_col')->nullable();
            });

            $innerQueries = $connection->pretend(static function () use ($connection): void {
                $connection->table('articles')->insert(['slug' => 'inner']);
            });

            $this->assertTrue($connection->pretending());

            try {
                $connection->pretend(static function () use ($connection, $failure): never {
                    $connection->table('articles')->insert(['slug' => 'failed']);

                    throw $failure;
                });
                $this->fail('Expected nested pretend callback to throw.');
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertTrue($connection->pretending());

            Schema::table('articles', static function (Blueprint $table): void {
                $table->string('after_col')->nullable();
            });
            $connection->table('articles')->insert(['slug' => 'after']);
        });

        $this->assertFalse($connection->pretending());
        $this->assertSame($failure, $caught);
        $this->assertSame(['insert into "articles" ("slug") values (\'inner\')'], array_column($innerQueries, 'query'));
        $this->assertSame([
            'alter table "articles" add column "before_col" varchar',
            'alter table "articles" add column "after_col" varchar',
            'insert into "articles" ("slug") values (\'after\')',
        ], array_column($outerQueries, 'query'));
        $this->assertFalse(Schema::hasColumn('articles', 'before_col'));
        $this->assertFalse(Schema::hasColumn('articles', 'after_col'));
        $this->assertSame(['original'], $connection->table('articles')->pluck('slug')->all());
    }

    protected function getBlueprint(
        string $grammar,
        string $table,
        Closure $callback,
    ): Blueprint {
        $grammarClass = 'Hypervel\Database\Schema\Grammars\\' . $grammar . 'Grammar';

        $connection = DB::connection();
        $connection->setSchemaGrammar(new $grammarClass($connection));

        return new Blueprint($connection, $table, $callback);
    }

    /**
     * Get the stored SQL for the given main-schema index.
     */
    protected function indexSql(string $index): ?string
    {
        return DB::connection()->scalar(
            "select sql from sqlite_schema where type = 'index' and name = ?",
            [$index],
        );
    }
}
