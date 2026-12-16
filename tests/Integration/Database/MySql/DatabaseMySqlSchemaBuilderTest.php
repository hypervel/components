<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\MySql;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;

use function array_column;
use function array_find;
use function array_replace;
use function str_starts_with;

#[RequiresPhpExtension('pdo_mysql')]
class DatabaseMySqlSchemaBuilderTest extends MySqlTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('database.connections.mysql_no_backslash_escapes', array_replace(
            $config->array('database.connections.mysql'),
            ['modes' => ['NO_BACKSLASH_ESCAPES']],
        ));
    }

    public function testAddCommentToTable(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->comment('This is a comment');
        });

        $tableInfo = DB::table('information_schema.tables')
            ->where('table_schema', $this->app->make('config')->string('database.connections.mysql.database'))
            ->where('table_name', 'users')
            ->select('table_comment as table_comment')
            ->first();

        $this->assertSame('This is a comment', $tableInfo->table_comment);

        Schema::drop('users');
    }

    #[DataProvider('schemaLiteralConnections')]
    public function testSchemaLiteralsPreserveQuotesAndBackslashes(string $connectionName): void
    {
        $connection = DB::connection($connectionName);
        $schema = $connection->getSchemaBuilder();
        $value = "O'Brien\\User";
        $schema->create('quoted_values', function (Blueprint $table) use ($value): void {
            $table->integer('id');
            $table->enum('role', [$value])->default($value)->comment($value);
            $table->comment($value);
        });

        $connection->table('quoted_values')->insert(['id' => 1]);

        $this->assertSame($value, $connection->table('quoted_values')->value('role'));
        $this->assertSame($value, collect($schema->getColumns('quoted_values'))->firstWhere('name', 'role')['comment']);
        $this->assertSame($value, collect($schema->getTables())->firstWhere('name', 'quoted_values')['comment']);
    }

    /**
     * Provide connections with each MySQL backslash escaping mode.
     *
     * @return list<array{string}>
     */
    public static function schemaLiteralConnections(): array
    {
        return [['mysql'], ['mysql_no_backslash_escapes']];
    }

    #[RequiresDatabase('mysql', '>=8.0.13')]
    public function testGetRawIndex(): void
    {
        Schema::create('table', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->rawIndex('(year(created_at))', 'table_raw_index');
        });

        $indexes = Schema::getIndexes('table');

        $this->assertSame([], collect($indexes)->firstWhere('name', 'table_raw_index')['columns']);
    }

    public function testWithoutForeignKeyConstraintsPreservesIncomingStateAndNests(): void
    {
        $connection = DB::connection();
        $outer = $connection->getSchemaBuilder();
        $inner = $connection->getSchemaBuilder();

        try {
            $outer->enableForeignKeyConstraints();

            $outer->withoutForeignKeyConstraints(function () use ($connection, $inner): void {
                $this->assertSame(0, (int) $connection->scalar('select @@foreign_key_checks'));

                $inner->withoutForeignKeyConstraints(function () use ($connection): void {
                    $this->assertSame(0, (int) $connection->scalar('select @@foreign_key_checks'));
                });

                $this->assertSame(0, (int) $connection->scalar('select @@foreign_key_checks'));
            });

            $this->assertSame(1, (int) $connection->scalar('select @@foreign_key_checks'));

            $outer->disableForeignKeyConstraints();
            $outer->withoutForeignKeyConstraints(function () use ($connection): void {
                $this->assertSame(0, (int) $connection->scalar('select @@foreign_key_checks'));
            });

            $this->assertSame(0, (int) $connection->scalar('select @@foreign_key_checks'));
        } finally {
            $outer->enableForeignKeyConstraints();
        }
    }

    #[RequiresDatabase('mysql', '<8.0.3')]
    public function testPretendRenameColumnOnMysql57ReadsLiveColumnsAndReportsMissingColumn(): void
    {
        $connection = DB::connection();

        Schema::create('legacy_rename_items', function (Blueprint $table): void {
            $table->string('01', 32)->default('padded');
            $table->integer('1')->default(7);
            $table->string('name')->nullable()->default('foo');
        });

        try {
            $sql = array_column(
                $connection->pretend(static function (): void {
                    Schema::table('legacy_rename_items', static function (Blueprint $table): void {
                        $table->renameColumn('1', 'numeric_one');
                        $table->renameColumn('NAME', 'title');
                        $table->renameColumn('missing', 'renamed');
                    });
                }),
                'query',
            );

            $numericRename = array_find(
                $sql,
                static fn (string $statement): bool => str_starts_with($statement, 'alter table `legacy_rename_items` change `1` `numeric_one` '),
            );
            $this->assertNotNull($numericRename);
            $this->assertMatchesRegularExpression('/\bint(?:\(\d+\))?\b/', $numericRename);
            $this->assertStringContainsString("default '7'", $numericRename);
            $this->assertStringNotContainsString('varchar', $numericRename);
            $this->assertStringNotContainsString('padded', $numericRename);

            $caseRename = array_find(
                $sql,
                static fn (string $statement): bool => str_starts_with($statement, 'alter table `legacy_rename_items` change `NAME` `title` '),
            );
            $this->assertNotNull($caseRename);
            $this->assertStringContainsString('varchar(255)', $caseRename);
            $this->assertStringContainsString("default 'foo'", $caseRename);

            $this->assertContains(
                '-- MySQL cannot preview renaming column [missing] on [legacy_rename_items] because the column does not exist yet.',
                $sql,
            );
            $this->assertSame(['01', '1', 'name'], Schema::getColumnListing('legacy_rename_items'));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Column [missing] does not exist on [legacy_rename_items].');

            Schema::table('legacy_rename_items', static function (Blueprint $table): void {
                $table->renameColumn('missing', 'renamed');
            });
        } finally {
            Schema::dropIfExists('legacy_rename_items');
        }
    }
}
