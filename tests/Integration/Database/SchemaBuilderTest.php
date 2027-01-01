<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Generator;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Console\TableCommand;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_diff;
use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function count;
use function in_array;
use function is_null;
use function is_resource;
use function random_bytes;
use function str_contains;
use function stream_get_contents;
use function strtolower;

class SchemaBuilderTest extends DatabaseTestCase
{
    protected function destroyDatabaseMigrations(): void
    {
        Schema::dropAllViews();
    }

    public function testDropAllTables(): void
    {
        Schema::create('table', function (Blueprint $table) {
            $table->increments('id');
        });

        Schema::dropAllTables();

        $this->artisan('migrate:install')->assertSuccessful();

        Schema::create('table', function (Blueprint $table) {
            $table->increments('id');
        });
    }

    public function testDropAllViews(): void
    {
        $this->expectNotToPerformAssertions();

        DB::statement('create view foo (id) as select 1');

        Schema::dropAllViews();

        DB::statement('create view foo (id) as select 1');
    }

    #[RequiresDatabase('sqlite')]
    public function testChangeToTinyInteger(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->string('test_column');
        });

        $blueprint = new Blueprint($this->getConnection(), 'test', function (Blueprint $table) {
            $table->tinyInteger('test_column')->change();
        });

        $blueprint->build();

        $this->assertSame('integer', Schema::getColumnType('test', 'test_column'));
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    #[DataProvider('dataProviderChangeToTextColumn')]
    public function testChangeToTextColumn(string $type): void
    {
        Schema::create('test', function (Blueprint $table): void {
            $table->integer('test_column');
        });

        $blueprint = new Blueprint($this->getConnection(), 'test', function (Blueprint $table) use ($type): void {
            $table->{$type}('test_column')->change();
        });

        $lowercase = strtolower($type);

        $expected = ["alter table `test` modify `test_column` {$lowercase} not null"];

        $this->assertEquals($expected, $blueprint->toSql());
    }

    /**
     * Provide text types for changing an integer column.
     */
    public static function dataProviderChangeToTextColumn(): Generator
    {
        yield 'tinyText' => ['tinyText'];
        yield 'text' => ['text'];
        yield 'mediumText' => ['mediumText'];
        yield 'longText' => ['longText'];
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    #[DataProvider('dataProviderChangeTextColumnToTextColumn')]
    public function testChangeTextColumnToTextColumn(string $type): void
    {
        Schema::create('test', static function (Blueprint $table): void {
            $table->text('test_column');
        });

        $blueprint = new Blueprint($this->getConnection(), 'test', function (Blueprint $table) use ($type): void {
            $table->{$type}('test_column')->change();
        });

        $lowercase = strtolower($type);

        $expected = ["alter table `test` modify `test_column` {$lowercase} not null"];

        $this->assertEquals($expected, $blueprint->toSql());
    }

    /**
     * Provide replacement types for a text column.
     */
    public static function dataProviderChangeTextColumnToTextColumn(): Generator
    {
        yield 'tinyText' => ['tinyText'];
        yield 'mediumText' => ['mediumText'];
        yield 'longText' => ['longText'];
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testModifyNullableColumn(): void
    {
        Schema::create('test', static function (Blueprint $table) {
            $table->string('not_null_column_to_not_null');
            $table->string('not_null_column_to_nullable');
            $table->string('nullable_column_to_nullable')->nullable();
            $table->string('nullable_column_to_not_null')->nullable();
        });

        $blueprint = new Blueprint($this->getConnection(), 'test', function ($table) {
            $table->text('not_null_column_to_not_null')->change();
            $table->text('not_null_column_to_nullable')->nullable()->change();
            $table->text('nullable_column_to_nullable')->nullable()->change();
            $table->text('nullable_column_to_not_null')->change();
        });

        $expected = [
            'alter table `test` modify `not_null_column_to_not_null` text not null',
            'alter table `test` modify `not_null_column_to_nullable` text null',
            'alter table `test` modify `nullable_column_to_nullable` text null',
            'alter table `test` modify `nullable_column_to_not_null` text not null',
        ];

        $this->assertEquals($expected, $blueprint->toSql());
    }

    public function testChangeNullableColumn(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->string('not_null_column_to_not_null');
            $table->string('not_null_column_to_nullable');
            $table->string('nullable_column_to_nullable')->nullable();
            $table->string('nullable_column_to_not_null')->nullable();
        });

        $columns = collect(Schema::getColumns('test'));

        $this->assertFalse($columns->firstWhere('name', 'not_null_column_to_not_null')['nullable']);
        $this->assertFalse($columns->firstWhere('name', 'not_null_column_to_nullable')['nullable']);
        $this->assertTrue($columns->firstWhere('name', 'nullable_column_to_nullable')['nullable']);
        $this->assertTrue($columns->firstWhere('name', 'nullable_column_to_not_null')['nullable']);

        Schema::table('test', function (Blueprint $table) {
            $table->text('not_null_column_to_not_null')->change();
            $table->text('not_null_column_to_nullable')->nullable()->change();
            $table->text('nullable_column_to_nullable')->nullable()->change();
            $table->text('nullable_column_to_not_null')->change();
        });

        $columns = collect(Schema::getColumns('test'));

        $this->assertFalse($columns->firstWhere('name', 'not_null_column_to_not_null')['nullable']);
        $this->assertTrue($columns->firstWhere('name', 'not_null_column_to_nullable')['nullable']);
        $this->assertTrue($columns->firstWhere('name', 'nullable_column_to_nullable')['nullable']);
        $this->assertFalse($columns->firstWhere('name', 'nullable_column_to_not_null')['nullable']);
    }

    public function testRenameColumnWithDefault(): void
    {
        Schema::create('test', static function (Blueprint $table) {
            $table->timestamp('foo')->useCurrent();
            $table->string('bar')->default('value');
            $table->string('literal_null')->default('NULL');
            $table->string('literal_timestamp')->default('CURRENT_TIMESTAMP');
            $table->string('label')->default("L'été");
            $table->string('path')->default('a\b');
            $table->string('symbol')->default('🎈');
            $table->float('single_precision', 24)->default(1.500001);
            $table->double('double_precision')->default(1.5);
            $table->string('nullable_value')->nullable()->default(null);
            $table->integer('zero')->default(0);
            $table->dateTime('fractional_timestamp', 3)->useCurrent();
        });

        $columns = Schema::getColumns('test');
        $defaultFoo = collect($columns)->firstWhere('name', 'foo')['default'];
        $defaultBar = collect($columns)->firstWhere('name', 'bar')['default'];
        $defaults = collect($columns)->pluck('default', 'name');

        $mysqlFamily = in_array($this->driver, ['mysql', 'mariadb'], true);

        $this->assertNull($defaults['nullable_value']);
        $this->assertSame([
            'foo' => null,
            'bar' => 'value',
            'literal_null' => 'NULL',
            'literal_timestamp' => 'CURRENT_TIMESTAMP',
            'label' => "L'été",
            'path' => $this->driver === 'mysql' ? 'a\b' : null,
            'symbol' => $mysqlFamily ? null : '🎈',
            'single_precision' => null,
            'double_precision' => $mysqlFamily ? '1.5' : null,
            'nullable_value' => null,
            'zero' => '0',
            'fractional_timestamp' => null,
        ], array_column($columns, 'default_literal', 'name'));

        Schema::table('test', static function (Blueprint $table) {
            $table->renameColumn('foo', 'new_foo');
            $table->renameColumn('bar', 'new_bar');
            $table->renameColumn('literal_null', 'new_literal_null');
            $table->renameColumn('literal_timestamp', 'new_literal_timestamp');
            $table->renameColumn('nullable_value', 'new_nullable_value');
            $table->renameColumn('zero', 'new_zero');
            $table->renameColumn('fractional_timestamp', 'new_fractional_timestamp');
        });

        $renamed = collect(Schema::getColumns('test'))->pluck('default', 'name');

        $this->assertEquals($defaultFoo, $renamed['new_foo']);
        $this->assertEquals($defaultBar, $renamed['new_bar']);
        foreach (['literal_null', 'literal_timestamp', 'nullable_value', 'zero', 'fractional_timestamp'] as $column) {
            $this->assertSame($defaults[$column], $renamed['new_' . $column]);
        }

        DB::table('test')->insert(['new_bar' => 'inserted']);
        $row = DB::table('test')->first();

        $this->assertSame('NULL', $row->new_literal_null);
        $this->assertSame('CURRENT_TIMESTAMP', $row->new_literal_timestamp);
        $this->assertSame("L'été", $row->label);
        $this->assertSame('a\b', $row->path);
        $this->assertSame('🎈', $row->symbol);
        $this->assertNull($row->new_nullable_value);
        $this->assertEquals(0, $row->new_zero);
        $this->assertNotNull($row->new_foo);
        $this->assertNotNull($row->new_fractional_timestamp);
    }

    #[RequiresDatabase('sqlite')]
    public function testModifyColumnWithZeroDefaultOnSqlite(): void
    {
        Schema::create('test', static function (Blueprint $table) {
            $table->integer('column_default_zero')->default(new Expression('0'));
            $table->integer('column_to_change');
        });

        Schema::table('test', function (Blueprint $table) {
            $table->smallInteger('column_to_change')->default(new Expression('0'))->change();
        });

        $columns = collect(Schema::getColumns('test'));

        $this->assertSame('0', $columns->firstWhere('name', 'column_default_zero')['default']);
        $this->assertSame('0', $columns->firstWhere('name', 'column_to_change')['default']);
    }

    #[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
    public function testCompoundPrimaryWithAutoIncrement(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->id();
            $table->uuid();

            $table->primary(['id', 'uuid']);
        });

        $this->assertTrue(collect(Schema::getColumns('test'))->firstWhere('name', 'id')['auto_increment']);
        $this->assertTrue(Schema::hasIndex('test', ['id', 'uuid'], 'primary'));
    }

    public function testModifyingAutoIncrementColumn(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->increments('id');
        });

        $this->assertTrue(collect(Schema::getColumns('test'))->firstWhere('name', 'id')['auto_increment']);
        $this->assertTrue(Schema::hasIndex('test', ['id'], 'primary'));

        Schema::table('test', function (Blueprint $table) {
            $table->bigIncrements('id')->change();
        });

        $this->assertTrue(collect(Schema::getColumns('test'))->firstWhere('name', 'id')['auto_increment']);
        $this->assertTrue(Schema::hasIndex('test', ['id'], 'primary'));
    }

    #[RequiresDatabase(['mysql', 'mariadb', 'sqlite'])]
    public function testModifyingColumnToAutoIncrementColumn(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
        });

        $this->assertFalse(collect(Schema::getColumns('test'))->firstWhere('name', 'id')['auto_increment']);
        $this->assertFalse(Schema::hasIndex('test', ['id'], 'primary'));

        Schema::table('test', function (Blueprint $table) {
            $table->bigIncrements('id')->primary()->change();
        });

        $this->assertTrue(collect(Schema::getColumns('test'))->firstWhere('name', 'id')['auto_increment']);
        $this->assertTrue(Schema::hasIndex('test', ['id'], 'primary'));
    }

    #[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
    public function testAddingAutoIncrementColumn(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->string('name');
        });

        Schema::table('test', function (Blueprint $table) {
            $table->bigIncrements('id');
        });

        $this->assertTrue(collect(Schema::getColumns('test'))->firstWhere('name', 'id')['auto_increment']);
        $this->assertTrue(Schema::hasIndex('test', ['id'], 'primary'));
    }

    public function testGetTables(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->comment('This is a comment');
            $table->increments('id');
        });

        Schema::create('bar', function (Blueprint $table) {
            $table->string('name');
        });

        Schema::create('baz', function (Blueprint $table) {
            $table->integer('votes');
        });

        $tables = Schema::getTables();

        $this->assertEmpty(array_diff(['foo', 'bar', 'baz'], array_column($tables, 'name')));
        $this->assertSame(array_fill(0, count($tables), null), array_column($tables, 'partition_of'));

        if (in_array($this->driver, ['mysql', 'mariadb', 'pgsql'])) {
            $this->assertNotEmpty(array_filter($tables, function ($table) {
                return $table['name'] === 'foo' && $table['comment'] === 'This is a comment';
            }));
        }
    }

    public function testMediumAndLongBinaryColumnsStoreValuesLargerThanABlob(): void
    {
        Schema::create('files', function (Blueprint $table): void {
            $table->mediumBinary('medium');
            $table->longBinary('long');
        });

        $this->assertSame(
            match ($this->driver) {
                'mysql', 'mariadb' => ['mediumblob', 'longblob'],
                'pgsql' => ['bytea', 'bytea'],
                default => ['blob', 'blob'],
            },
            [Schema::getColumnType('files', 'medium'), Schema::getColumnType('files', 'long')]
        );

        $bytes = random_bytes(1024 * 1024);

        DB::table('files')->insert(['medium' => new BinaryParameter($bytes), 'long' => new BinaryParameter($bytes)]);

        // PostgreSQL returns bytea values as streams.
        $values = array_map(
            fn (mixed $value): string => is_resource($value) ? stream_get_contents($value) : $value,
            (array) DB::table('files')->first()
        );

        $this->assertSame(['medium' => $bytes, 'long' => $bytes], $values);
    }

    public function testHasView(): void
    {
        DB::statement('create view foo (id) as select 1');

        $this->assertTrue(Schema::hasView('foo'));
    }

    public function testGetViews(): void
    {
        DB::statement('create view foo (id) as select 1');
        DB::statement('create view bar (name) as select 1');
        DB::statement('create view baz (votes) as select 1');

        $views = Schema::getViews();

        $this->assertEmpty(array_diff(['foo', 'bar', 'baz'], array_column($views, 'name')));
    }

    #[RequiresDatabase('pgsql')]
    public function testGetAndDropTypes(): void
    {
        DB::statement('create type pseudo_foo');
        DB::statement('create type comp_foo as (f1 int, f2 text)');
        DB::statement("create type enum_foo as enum ('new', 'open', 'closed')");
        DB::statement('create type range_foo as range (subtype = float8)');
        DB::statement('create domain domain_foo as text');
        DB::statement('create type base_foo');
        DB::statement("create function foo_in(cstring) returns base_foo language internal immutable strict parallel safe as 'int2in'");
        DB::statement("create function foo_out(base_foo) returns cstring language internal immutable strict parallel safe as 'int2out'");
        DB::statement('create type base_foo (input = foo_in, output = foo_out)');

        $types = Schema::getTypes();

        $this->assertCount(13, $types);

        $this->assertTrue(collect($types)->contains(fn ($type) => $type['name'] === 'pseudo_foo' && $type['type'] === 'pseudo' && ! $type['implicit']));
        $this->assertTrue(collect($types)->contains(fn ($type) => $type['name'] === 'comp_foo' && $type['type'] === 'composite' && ! $type['implicit']));
        $this->assertTrue(collect($types)->contains(fn ($type) => $type['name'] === 'enum_foo' && $type['type'] === 'enum' && ! $type['implicit']));
        $this->assertTrue(collect($types)->contains(fn ($type) => $type['name'] === 'range_foo' && $type['type'] === 'range' && ! $type['implicit']));
        $this->assertTrue(collect($types)->contains(fn ($type) => $type['name'] === 'domain_foo' && $type['type'] === 'domain' && ! $type['implicit']));
        $this->assertTrue(collect($types)->contains(fn ($type) => $type['name'] === 'base_foo' && $type['type'] === 'base' && ! $type['implicit']));

        Schema::dropAllTypes();
        $types = Schema::getTypes();

        $this->assertEmpty($types);
    }

    public function testGetColumns(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->id();
            $table->string('bar')->nullable();
            $table->string('baz')->default('test');
        });

        $columns = Schema::getColumns('foo');

        $this->assertCount(3, $columns);
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'id' && $column['auto_increment'] && ! $column['nullable']
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'bar' && $column['nullable']
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'baz' && ! $column['nullable'] && str_contains($column['default'], 'test')
        ));
    }

    public function testGetColumnsWithUnknownTable(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->id();
            $table->string('bar')->nullable();
        });

        $columns = Schema::getColumns('baz');

        $this->assertIsArray($columns);
        $this->assertEmpty($columns);
    }

    public function testGetColumn(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->id();
            $table->string('bar')->nullable();
            $table->string('baz')->default('test');
        });

        $column = Schema::getColumn('foo', 'bar');

        $this->assertSame('bar', $column['name']);
        $this->assertTrue($column['nullable']);
    }

    public function testGetColumnIsCaseInsensitive(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->string('bar');
            $table->string('Émail');
        });

        $this->assertSame('bar', Schema::getColumn('foo', 'BAR')['name']);
        $this->assertSame('Émail', Schema::getColumn('foo', 'émail')['name']);
    }

    public function testGetColumnWithUnknownColumn(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->id();
            $table->string('bar')->nullable();
        });

        $column = Schema::getColumn('foo', 'baz');

        $this->assertIsArray($column);
        $this->assertEmpty($column);
    }

    public function testGetColumnsOnView(): void
    {
        DB::statement('create view foo (bar) as select 1');

        $columns = Schema::getColumns('foo');

        $this->assertCount(1, $columns);
        $this->assertSame('bar', $columns[0]['name']);
    }

    public function testGetColumnOnView(): void
    {
        DB::statement('create view foo (bar) as select 1');

        $column = Schema::getColumn('foo', 'bar');

        $this->assertSame('bar', $column['name']);
    }

    public function testGetColumnOnViewWithUnknownColumn(): void
    {
        DB::statement('create view foo (bar) as select 1');

        $column = Schema::getColumn('foo', 'baz');

        $this->assertIsArray($column);
        $this->assertEmpty($column);
    }

    public function testGetIndexes(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->string('bar')->index('my_index');
        });

        $indexes = Schema::getIndexes('foo');

        $this->assertCount(1, $indexes);
        $this->assertTrue(
            $indexes[0]['name'] === 'my_index'
            && $indexes[0]['columns'] === ['bar']
            && ! $indexes[0]['unique']
            && ! $indexes[0]['primary']
        );
        $this->assertTrue(Schema::hasIndex('foo', 'my_index'));
        $this->assertTrue(Schema::hasIndex('foo', ['bar']));
        $this->assertFalse(Schema::hasIndex('foo', 'my_index', 'primary'));
        $this->assertFalse(Schema::hasIndex('foo', ['bar'], 'unique'));
    }

    public function testGetPartialIndexMetadata(): void
    {
        Schema::create('partial_index_records', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->unsignedBigInteger('account_id');
            $table->dateTime('archived_at')->nullable();
            $table->index(
                ['account_id', 'archived_at'],
                'partial_index_records_active_index',
            )->whereNotNull('archived_at');
        });

        $indexes = Schema::getIndexes('partial_index_records');
        $driver = DB::connection()->getDriverName();

        $this->assertCount(3, $indexes);

        foreach ($indexes as $index) {
            $this->assertSame(
                ['name', 'columns', 'key_columns', 'type', 'unique', 'primary', 'partial'],
                array_keys($index),
            );
        }

        $this->assertSame([
            'name' => 'partial_index_records_active_index',
            'columns' => ['account_id', 'archived_at'],
            'key_columns' => ['account_id', 'archived_at'],
            'type' => $driver === 'sqlite' ? null : 'btree',
            'unique' => false,
            'primary' => false,
            'partial' => in_array($driver, ['pgsql', 'sqlite'], true),
        ], collect($indexes)->firstWhere('name', 'partial_index_records_active_index'));

        $this->assertSame([
            'name' => 'partial_index_records_email_unique',
            'columns' => ['email'],
            'key_columns' => ['email'],
            'type' => $driver === 'sqlite' ? null : 'btree',
            'unique' => true,
            'primary' => false,
            'partial' => false,
        ], collect($indexes)->firstWhere('name', 'partial_index_records_email_unique'));
    }

    public function testHasIndexNameIsCaseInsensitive(): void
    {
        Schema::create('foo', function (Blueprint $table): void {
            $table->string('bar')->index('IDX_MyIndex');
        });

        $this->assertTrue(Schema::hasIndex('foo', 'IDX_MyIndex'));
        $this->assertTrue(Schema::hasIndex('foo', 'idx_myindex'));
        $this->assertSame('idx_myindex', Schema::getIndexes('foo')[0]['name']);
    }

    public function testGetUniqueIndexes(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->id();
            $table->string('bar');
            $table->integer('baz');

            $table->unique(['baz', 'bar']);
        });

        $indexes = Schema::getIndexes('foo');

        $this->assertCount(2, $indexes);
        $this->assertTrue(collect($indexes)->contains(
            fn ($index) => $index['columns'] === ['id'] && $index['primary']
        ));
        $this->assertTrue(collect($indexes)->contains(
            fn ($index) => $index['name'] === 'foo_baz_bar_unique' && $index['columns'] === ['baz', 'bar'] && $index['unique']
        ));
        $this->assertTrue(Schema::hasIndex('foo', 'foo_baz_bar_unique'));
        $this->assertTrue(Schema::hasIndex('foo', 'foo_baz_bar_unique', 'unique'));
        $this->assertTrue(Schema::hasIndex('foo', ['baz', 'bar']));
        $this->assertTrue(Schema::hasIndex('foo', ['baz', 'bar'], 'unique'));
        $this->assertFalse(Schema::hasIndex('foo', ['baz', 'bar'], 'primary'));
    }

    #[RequiresDatabase(['mysql', 'pgsql', 'sqlite'])]
    public function testExpressionIndexesDoNotExposePartialColumnLists(): void
    {
        Schema::create('index_facts', function (Blueprint $table): void {
            $table->integer('account_id');
            $table->string('name');
            $table->rawIndex('(lower(name))', 'expression_key');
            $table->index('name', 'plain_key');
        });
        DB::statement('CREATE UNIQUE INDEX mixed_key ON index_facts (account_id, (lower(name)))');
        DB::table('index_facts')->insert([
            ['account_id' => 1, 'name' => 'first'],
            ['account_id' => 1, 'name' => 'second'],
        ]);
        $indexes = array_column(Schema::getIndexes('index_facts'), null, 'name');

        $this->assertSame([], $indexes['mixed_key']['columns']);
        $this->assertSame(['account_id', null], $indexes['mixed_key']['key_columns']);
        $this->assertSame([], $indexes['expression_key']['columns']);
        $this->assertSame([null], $indexes['expression_key']['key_columns']);
        $this->assertSame(['name'], $indexes['plain_key']['columns']);
        $this->assertTrue(Schema::hasIndex('index_facts', 'mixed_key', 'unique'));
        $this->assertFalse(Schema::hasIndex('index_facts', ['account_id'], 'unique'));

        $this->artisan('db:table', ['table' => 'index_facts'])
            ->assertOutputContains('account_id, (expression)')
            ->assertOutputContains('compound')
            ->assertExitCode(0);
        $this->artisan('db:table', ['table' => 'index_facts', '--json' => true])
            ->assertOutputContains('"columns":[],"key_columns":["account_id",null]')
            ->assertExitCode(0);
    }

    public function testTableCommandReportsAMissingTableOnTheErrorStream(): void
    {
        $command = $this->app->make(TableCommand::class);
        $command->setHypervel($this->app);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['table' => 'missing_facts', '--json' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString("Table [missing_facts] doesn't exist.", $tester->getErrorOutput());
    }

    public function testGetIndexesWithCompositeKeys(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->unsignedBigInteger('key');
            $table->string('bar')->unique();
            $table->integer('baz');

            $table->primary(['baz', 'key']);
        });

        $indexes = Schema::getIndexes('foo');

        $this->assertCount(2, $indexes);
        $this->assertTrue(collect($indexes)->contains(
            fn ($index) => $index['columns'] === ['baz', 'key'] && $index['primary']
        ));
        $this->assertTrue(collect($indexes)->contains(
            fn ($index) => $index['name'] === 'foo_bar_unique' && $index['columns'] === ['bar'] && $index['unique']
        ));
    }

    #[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
    public function testGetFullTextIndexes(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('body');

            $table->fulltext(['body', 'title']);
        });

        $indexes = Schema::getIndexes('articles');

        $this->assertCount(2, $indexes);
        $this->assertTrue(collect($indexes)->contains(fn ($index) => $index['columns'] === ['id'] && $index['primary']));
        $this->assertTrue(collect($indexes)->contains('name', 'articles_body_title_fulltext'));
    }

    public function testHasIndexOrder(): void
    {
        Schema::create('foo', function (Blueprint $table) {
            $table->integer('bar');
            $table->integer('baz');
            $table->integer('qux');

            $table->unique(['bar', 'baz']);
            $table->index(['baz', 'bar']);
            $table->index(['baz', 'qux']);
        });

        $this->assertTrue(Schema::hasIndex('foo', ['bar', 'baz']));
        $this->assertTrue(Schema::hasIndex('foo', ['bar', 'baz'], 'unique'));
        $this->assertTrue(Schema::hasIndex('foo', ['baz', 'bar']));
        $this->assertFalse(Schema::hasIndex('foo', ['baz', 'bar'], 'unique'));
        $this->assertTrue(Schema::hasIndex('foo', ['baz', 'qux']));
        $this->assertFalse(Schema::hasIndex('foo', ['qux', 'baz']));
    }

    public function testGetForeignKeys(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnUpdate()->nullOnDelete();
        });

        $foreignKeys = Schema::getForeignKeys('posts');

        $this->assertCount(1, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(
            fn ($foreign) => $foreign['columns'] === ['user_id']
                && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['id']
                && $foreign['on_update'] === 'cascade' && $foreign['on_delete'] === 'set null'
        ));
    }

    public function testGetCompoundForeignKeys(): void
    {
        Schema::create('parent', function (Blueprint $table) {
            $table->id();
            $table->integer('a');
            $table->integer('b,key');

            $table->unique(['b,key', 'a'], 'parent_pair');
        });

        $index = collect(Schema::getIndexes('parent'))->firstWhere('name', 'parent_pair');
        $this->assertSame(['b,key', 'a'], $index['columns']);
        $this->assertSame(['b,key', 'a'], $index['key_columns']);

        Schema::create('child', function (Blueprint $table) {
            $table->integer('c');
            $table->integer('d,key');

            $table->foreign(['d,key', 'c'], 'test_fk')->references(['b,key', 'a'])->on('parent');
        });

        $foreignKeys = Schema::getForeignKeys('child');

        $this->assertCount(1, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(
            fn ($foreign) => $foreign['columns'] === ['d,key', 'c']
                && $foreign['foreign_table'] === 'parent'
                && $foreign['foreign_columns'] === ['b,key', 'a']
        ));
    }

    #[RequiresDatabase('sqlite')]
    public function testImplicitForeignKeysResolveCompositeParentColumnsWhenAvailable(): void
    {
        DB::statement('CREATE TABLE child ("from,a" INTEGER, "from,b" INTEGER, FOREIGN KEY ("from,a", "from,b") REFERENCES parent)');

        $foreign = Schema::getForeignKeys('child')[0];
        $this->assertSame(['from,a', 'from,b'], $foreign['columns']);
        $this->assertSame([], $foreign['foreign_columns']);

        DB::statement('CREATE TABLE parent ("id,one" INTEGER, "id,two" INTEGER, PRIMARY KEY ("id,two", "id,one"))');

        $this->assertSame(['id,two', 'id,one'], Schema::getForeignKeys('child')[0]['foreign_columns']);
    }

    public function testCreateOrdersSelfReferencingKeyTargetsBeforeForeignKeys(): void
    {
        Schema::enableForeignKeyConstraints();

        Schema::create('create_key_ordering', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('parent_id')->nullable();
            $table->foreign('parent_id')->references('id')->on('create_key_ordering');
            $table->string('code');
            $table->string('parent_code')->nullable();
            $table->foreign('parent_code')->references('code')->on('create_key_ordering');
            $table->unique('code');
        });

        $this->assertTrue(Schema::hasIndex('create_key_ordering', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('create_key_ordering', ['code'], 'unique'));
        $this->assertTrue(collect(Schema::getForeignKeys('create_key_ordering'))->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === ['parent_id']
                && $foreignKey['foreign_columns'] === ['id'],
        ));
        $this->assertTrue(collect(Schema::getForeignKeys('create_key_ordering'))->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === ['parent_code']
                && $foreignKey['foreign_columns'] === ['code'],
        ));

        DB::table('create_key_ordering')->insert(['id' => 1, 'code' => 'root']);
        DB::table('create_key_ordering')->insert([
            'id' => 2,
            'parent_id' => 1,
            'code' => 'child',
            'parent_code' => 'root',
        ]);

        $this->assertInvalidReferenceIsRejected('create_key_ordering', [
            'id' => 3,
            'parent_id' => 999,
            'code' => 'invalid',
        ]);
    }

    public function testAlterPlacesGeneratedSelfReferencingKeyTargetsBeforeForeignKeys(): void
    {
        Schema::enableForeignKeyConstraints();

        Schema::create('alter_key_ordering', function (Blueprint $table): void {
            $table->string('seed')->nullable();
        });

        Schema::table('alter_key_ordering', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('parent_id')->nullable();
            $table->foreign('parent_id')->references('id')->on('alter_key_ordering');
            $table->string('code')->unique();
            $table->string('parent_code')->nullable();
            $table->foreign('parent_code')->references('code')->on('alter_key_ordering');
        });

        $this->assertTrue(Schema::hasIndex('alter_key_ordering', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('alter_key_ordering', ['code'], 'unique'));
        $this->assertTrue(collect(Schema::getForeignKeys('alter_key_ordering'))->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === ['parent_id']
                && $foreignKey['foreign_columns'] === ['id'],
        ));
        $this->assertTrue(collect(Schema::getForeignKeys('alter_key_ordering'))->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === ['parent_code']
                && $foreignKey['foreign_columns'] === ['code'],
        ));

        DB::table('alter_key_ordering')->insert(['id' => 1, 'code' => 'root']);
        DB::table('alter_key_ordering')->insert([
            'id' => 2,
            'parent_id' => 1,
            'code' => 'child',
            'parent_code' => 'root',
        ]);

        $this->assertInvalidReferenceIsRejected('alter_key_ordering', [
            'id' => 3,
            'code' => 'invalid',
            'parent_code' => 'missing',
        ]);
    }

    #[RequiresDatabase('mariadb')]
    public function testMariaDbOrdersOrdinaryIndexTargetsBeforeSelfReferencingForeignKeys(): void
    {
        Schema::enableForeignKeyConstraints();

        Schema::create('create_index_ordering', function (Blueprint $table): void {
            $table->integer('target');
            $table->integer('parent_target')->nullable();
            $table->foreign('parent_target')->references('target')->on('create_index_ordering');
            $table->index('target');
        });

        Schema::create('alter_index_ordering', function (Blueprint $table): void {
            $table->string('seed')->nullable();
        });
        Schema::table('alter_index_ordering', function (Blueprint $table): void {
            $table->integer('target')->index();
            $table->integer('parent_target')->nullable();
            $table->foreign('parent_target')->references('target')->on('alter_index_ordering');
        });

        foreach (['create_index_ordering', 'alter_index_ordering'] as $table) {
            $this->assertTrue(Schema::hasIndex($table, ['target']));
            $this->assertTrue(collect(Schema::getForeignKeys($table))->contains(
                fn (array $foreignKey): bool => $foreignKey['columns'] === ['parent_target']
                    && $foreignKey['foreign_columns'] === ['target'],
            ));

            DB::table($table)->insert(['target' => 1]);
            DB::table($table)->insert(['target' => 2, 'parent_target' => 1]);
            $this->assertInvalidReferenceIsRejected($table, ['target' => 3, 'parent_target' => 999]);
        }
    }

    public function testAlteringTableWithForeignKeyConstraintsEnabled(): void
    {
        Schema::enableForeignKeyConstraints();

        Schema::create('parents', function (Blueprint $table) {
            $table->id();
            $table->text('name');
        });

        Schema::create('children', function (Blueprint $table) {
            $table->foreignId('parent_id')->constrained();
        });

        $id = DB::table('parents')->insertGetId(['name' => 'foo']);
        DB::table('children')->insert(['parent_id' => $id]);

        Schema::table('parents', function (Blueprint $table) {
            $table->string('name')->change();
        });

        $foreignKeys = Schema::getForeignKeys('children');

        $this->assertCount(1, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(
            fn ($foreign) => $foreign['columns'] === ['parent_id']
                && $foreign['foreign_table'] === 'parents' && $foreign['foreign_columns'] === ['id']
        ));
    }

    #[RequiresDatabase('mariadb')]
    public function testSystemVersionedTables(): void
    {
        DB::statement('create table `test` (`foo` int) WITH system versioning;');

        $this->assertTrue(Schema::hasTable('test'));

        Schema::dropAllTables();

        $this->artisan('migrate:install')->assertSuccessful();

        DB::statement('create table `test` (`foo` int) WITH system versioning;');
    }

    #[RequiresDatabase('sqlite')]
    public function testAddingStoredColumnOnSqlite(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->integer('price');
        });

        Schema::table('test', function (Blueprint $table) {
            $table->integer('virtual_column')->virtualAs('"price" - 5');
            $table->integer('stored_column')->storedAs('"price" - 5');
        });

        $this->assertTrue(Schema::hasColumns('test', ['virtual_column', 'stored_column']));
    }

    #[RequiresDatabase('sqlite')]
    public function testModifyingStoredColumnOnSqlite(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->integer('price');
            $table->integer('virtual_price')->virtualAs('price - 2');
            $table->integer('stored_price')->storedAs('price - 4');
            $table->integer('virtual_price_changed')->virtualAs('price - 6');
            $table->integer('stored_price_changed')->storedAs('price - 8');
        });

        DB::table('test')->insert(['price' => 100]);

        Schema::table('test', function (Blueprint $table) {
            $table->integer('virtual_price_changed')->virtualAs('price - 5')->change();
            $table->integer('stored_price_changed')->storedAs('price - 7')->change();
        });

        $this->assertEquals(
            ['price' => 100, 'virtual_price' => 98, 'stored_price' => 96, 'virtual_price_changed' => 95, 'stored_price_changed' => 93],
            (array) DB::table('test')->first()
        );

        $columns = Schema::getColumns('test');

        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'virtual_price' && $column['generation']['type'] === 'virtual'
                && $column['generation']['expression'] === 'price - 2'
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'stored_price' && $column['generation']['type'] === 'stored'
                && $column['generation']['expression'] === 'price - 4'
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'virtual_price_changed' && $column['generation']['type'] === 'virtual'
                && $column['generation']['expression'] === 'price - 5'
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'stored_price_changed' && $column['generation']['type'] === 'stored'
                && $column['generation']['expression'] === 'price - 7'
        ));
    }

    // PostgreSQL added virtual columns in 18. The other drivers already support them.
    #[RequiresDatabase(['mysql', 'mariadb', 'sqlite', 'pgsql' => '>=18'])]
    public function testGettingGeneratedColumns(): void
    {
        Schema::create('test', function (Blueprint $table) {
            $table->integer('price');

            $table->integer('virtual_price')->virtualAs('price - 5');
            $table->integer('stored_price')->storedAs('price - 10');
        });

        $columns = Schema::getColumns('test');

        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'price' && is_null($column['generation'])
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'virtual_price'
                && $column['generation']['type'] === 'virtual'
                && match ($this->driver) {
                    'mysql' => $column['generation']['expression'] === '(`price` - 5)',
                    'mariadb' => $column['generation']['expression'] === '`price` - 5',
                    'pgsql' => $column['generation']['expression'] === '(price - 5)',
                    default => $column['generation']['expression'] === 'price - 5',
                }
        ));
        $this->assertTrue(collect($columns)->contains(
            fn ($column) => $column['name'] === 'stored_price'
                && $column['generation']['type'] === 'stored'
                && match ($this->driver) {
                    'mysql' => $column['generation']['expression'] === '(`price` - 10)',
                    'mariadb' => $column['generation']['expression'] === '`price` - 10',
                    'pgsql' => $column['generation']['expression'] === '(price - 10)',
                    default => $column['generation']['expression'] === 'price - 10',
                }
        ));
    }

    public function testDropExplicitlyNamedForeignKeyByColumnsAndName(): void
    {
        Schema::create('named_fk_parents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('named_fk_children', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('parent_id');
            $table->foreign(
                ['tenant_id', 'parent_id'],
                'named_fk_children_parent_fk',
            )->references(['tenant_id', 'id'])->on('named_fk_parents');
        });

        $matchesConstraint = static fn (array $foreignKey): bool => $foreignKey['columns'] === ['tenant_id', 'parent_id']
            && $foreignKey['foreign_table'] === 'named_fk_parents'
            && $foreignKey['foreign_columns'] === ['tenant_id', 'id'];

        $this->assertTrue(
            collect(Schema::getForeignKeys('named_fk_children'))
                ->contains($matchesConstraint),
        );

        Schema::table('named_fk_children', function (Blueprint $table): void {
            $table->dropForeign(
                ['tenant_id', 'parent_id'],
                'named_fk_children_parent_fk',
            );
        });

        $this->assertFalse(
            collect(Schema::getForeignKeys('named_fk_children'))
                ->contains($matchesConstraint),
        );

        Schema::table('named_fk_children', function (Blueprint $table): void {
            $table->foreign(
                ['tenant_id', 'parent_id'],
                'named_fk_children_parent_fk',
            )->references(['tenant_id', 'id'])->on('named_fk_parents');
        });

        $this->assertTrue(
            collect(Schema::getForeignKeys('named_fk_children'))
                ->contains($matchesConstraint),
        );
    }

    #[RequiresDatabase('sqlite')]
    public function testAddForeignKeysOnSqlite(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->string('title')->unique();
        });

        Schema::table('posts', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->index()->constrained();
            $table->string('user_name');
            $table->foreign('user_name')->references('name')->on('users');
        });

        $foreignKeys = Schema::getForeignKeys('posts');
        $this->assertCount(2, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_id'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['id']));
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_name'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['name']));
        $this->assertTrue(Schema::hasColumns('posts', ['title', 'user_id', 'user_name']));
        $this->assertTrue(Schema::hasIndex('posts', ['user_id']));
        $this->assertTrue(Schema::hasIndex('posts', ['title'], 'unique'));
    }

    #[RequiresDatabase('sqlite')]
    public function testDropForeignKeysOnSqlite(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->index()->constrained();
            $table->string('user_name')->unique();
            $table->foreign('user_name')->references('name')->on('users');
        });

        $foreignKeys = Schema::getForeignKeys('posts');
        $this->assertCount(2, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_id'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['id']));
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_name'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['name']));
        $this->assertTrue(Schema::hasIndex('posts', ['id'], 'primary'));

        Schema::table('posts', function (Blueprint $table) {
            $table->string('title')->unique();
            $table->dropIndex(['user_id']);
            $table->dropForeign(['user_id']);
            $table->dropColumn('user_id');
        });

        $foreignKeys = Schema::getForeignKeys('posts');
        $this->assertCount(1, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_name'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['name']));
        $this->assertTrue(Schema::hasColumns('posts', ['user_name', 'title']));
        $this->assertTrue(Schema::hasIndex('posts', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('posts', ['title'], 'unique'));
        $this->assertTrue(Schema::hasIndex('posts', ['user_name'], 'unique'));
        $this->assertFalse(Schema::hasColumn('posts', 'user_id'));
        $this->assertFalse(Schema::hasIndex('posts', ['user_id']));
    }

    #[RequiresDatabase('sqlite')]
    public function testAddAndDropPrimaryOnSqlite(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->index()->constrained();
            $table->string('user_name')->unique();
            $table->foreign('user_name')->references('name')->on('users');
        });

        Schema::table('posts', function (Blueprint $table) {
            $table->string('title')->primary();
            $table->dropIndex(['user_id']);
            $table->dropForeign(['user_id']);
            $table->dropColumn('user_id');
        });

        $foreignKeys = Schema::getForeignKeys('posts');
        $this->assertCount(1, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_name'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['name']));
        $this->assertTrue(Schema::hasColumns('posts', ['user_name', 'title']));
        $this->assertTrue(Schema::hasIndex('posts', ['title'], 'primary'));
        $this->assertTrue(Schema::hasIndex('posts', ['user_name'], 'unique'));
        $this->assertFalse(Schema::hasColumn('posts', 'user_id'));
        $this->assertFalse(Schema::hasIndex('posts', ['user_id']));

        Schema::table('posts', function (Blueprint $table) {
            $table->dropPrimary();
            $table->integer('votes');
        });

        $foreignKeys = Schema::getForeignKeys('posts');
        $this->assertCount(1, $foreignKeys);
        $this->assertTrue(collect($foreignKeys)->contains(fn ($foreign) => $foreign['columns'] === ['user_name'] && $foreign['foreign_table'] === 'users' && $foreign['foreign_columns'] === ['name']));
        $this->assertTrue(Schema::hasColumns('posts', ['user_name', 'title', 'votes']));
        $this->assertFalse(Schema::hasIndex('posts', ['title'], 'primary'));
        $this->assertTrue(Schema::hasIndex('posts', ['user_name'], 'unique'));
    }

    public function testAddingMacros(): void
    {
        Schema::macro('foo', fn () => 'foo');

        $this->assertSame('foo', Schema::foo());

        Schema::macro('hasForeignKeyForColumn', function (string $column, string $table, string $foreignTable) {
            return collect(Schema::getForeignKeys($table))
                ->contains(function (array $foreignKey) use ($column, $foreignTable) {
                    return collect($foreignKey['columns'])->contains($column)
                        && $foreignKey['foreign_table'] === $foreignTable;
                });
        });

        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->string('body');
        });

        Schema::create('answers', function (Blueprint $table) {
            $table->id();
            $table->string('body');
            $table->foreignId('question_id')->constrained();
        });

        $this->assertTrue(Schema::hasForeignKeyForColumn('question_id', 'answers', 'questions'));
        $this->assertFalse(Schema::hasForeignKeyForColumn('body', 'answers', 'questions'));
    }

    /**
     * Assert that an invalid foreign-key reference is rejected.
     *
     * @param array<string, mixed> $values
     */
    private function assertInvalidReferenceIsRejected(string $table, array $values): void
    {
        try {
            DB::table($table)->insert($values);
            $this->fail("Expected the invalid reference on [{$table}] to be rejected.");
        } catch (QueryException) {
        }

        $this->assertFalse(DB::table($table)->where($values)->exists());
    }
}
