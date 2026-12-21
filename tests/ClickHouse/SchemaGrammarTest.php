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
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\ColumnDefinition;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function range;
use function ucfirst;

class SchemaGrammarTest extends TestCase
{
    use VerifiesDoubles;

    public function testDescribeAndMutationQueriesKeepIdentifiersAndBoundValuesSeparate(): void
    {
        $connection = $this->connection();
        $connection->setTablePrefix('app_');
        $grammar = new Grammar($connection);
        $mutationSql = 'select mutation_id, database, table, command, create_time, finish_time, parts_to_do, is_done, is_killed, '
            . 'latest_failed_part, latest_fail_time, latest_fail_reason, latest_fail_error_code_name '
            . 'from system.mutations where database = ? and table = ?';

        $this->assertSame('describe table `tenant``db`.`app_events`', $grammar->compileDescribeColumns('tenant`db.events'));
        $this->assertSame($mutationSql, $grammar->compileMutations());
        $this->assertSame($mutationSql . ' and mutation_id = ? limit 1', $grammar->compileMutations(true));
        $this->assertSame('kill mutation where database = ? and table = ? and mutation_id = ?', $grammar->compileKillMutation());
    }

    public function testDatabaseCreationAndSynchronousDropUseTheNativeSchemaBoundary(): void
    {
        $connection = $this->connection();
        $schema = $connection->getSchemaBuilder();
        $this->assertInstanceOf(Grammar::class, $connection->getSchemaGrammar());
        $this->assertFalse($connection->getSchemaGrammar()->supportsSchemaTransactions());
        $logs = $connection->pretend(function () use ($schema): void {
            $this->assertTrue($schema->createDatabase('tenant`data\archive'));
            $this->assertTrue($schema->dropDatabaseIfExists('tenant`data\archive'));
        });

        $this->assertSame([
            'create database `tenant``data\\\archive`',
            'drop database if exists `tenant``data\\\archive` sync',
        ], array_column($logs, 'query'));
        $this->assertSame([[], []], array_column($logs, 'bindings'));
    }

    #[DataProvider('floatingPointSettings')]
    public function testStorageSettingsPreserveFloatLiteralsOnCreateAndAlter(float $value, string $literal): void
    {
        $connection = $this->connection();
        $schema = $connection->getSchemaBuilder();
        $logs = $connection->pretend(function () use ($schema, $value): void {
            $schema->create('events', function (Blueprint $table) use ($value): void {
                $table->uint64('id');
                $table->orderBy('id');
                $table->settings(['merge_selector_base' => $value]);
            });
            $schema->table('events', fn (Blueprint $table) => $table->settings(['merge_selector_base' => $value]));
        });

        $this->assertSame([
            'create table `events` (`id` UInt64) engine = MergeTree order by (`id`) settings `merge_selector_base` = ' . $literal,
            'alter table `events` modify setting `merge_selector_base` = ' . $literal,
        ], array_column($logs, 'query'));
    }

    /**
     * Supply native float literals without relying on PHP's string-cast precision.
     */
    public static function floatingPointSettings(): iterable
    {
        yield 'whole float' => [1.0, '1.0'];
        yield 'precise float' => [1.2345678901234567, '1.2345678901234567'];
        yield 'negative zero' => [-0.0, '-0.0'];
        yield 'not a number' => [NAN, 'nan'];
        yield 'positive infinity' => [INF, 'inf'];
        yield 'negative infinity' => [-INF, '-inf'];
    }

    public function testTableExistenceUsesTheWriterWithExactDatabaseAndPrefixedTableNames(): void
    {
        $connection = $this->connection();
        $connection->setTablePrefix('test_');
        $suffix = " and engine not in ('View', 'MaterializedView', 'Dictionary')";
        $connection->expects('selectResult')->with(
            "select count() > 0 as `exists` from system.tables where database = currentDatabase() and name = 'test_events'" . $suffix,
            [],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->retryOnConnectionLoss === false),
        )->returns(new Result(new Collection([(object) ['exists' => 1]]), [], 'exists'));
        $connection->expects('selectResult')->with(
            "select count() > 0 as `exists` from system.tables where database = 'other\\'db' and name = 'test_missing\\\\table'" . $suffix,
            [],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->retryOnConnectionLoss === false),
        )->returns(new Result(new Collection([(object) ['exists' => 0]]), [], 'missing'));

        $schema = $connection->getSchemaBuilder();
        $this->assertTrue($schema->hasTable('events'));
        $this->assertFalse($schema->hasTable("other'db.missing\\table"));
    }

    /**
     * Build the actual schema and query grammars without opening an endpoint.
     */
    protected function connection(): Connection
    {
        $config = [
            'name' => 'clickhouse',
            'driver' => 'clickhouse',
            'host' => 'not-opened.invalid',
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
        ];

        return Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
    }

    #[DataProvider('laravelTypes')]
    public function testLaravelColumnTypesCompileWithHonestNativeMappings(string $method, array $arguments, string $type): void
    {
        [$blueprint, $grammar] = $this->schema();
        $column = $blueprint->{$method}('value', ...$arguments);

        $this->assertSame('`value` ' . $type, $grammar->columnSql($blueprint, $column));
    }

    /**
     * Provide inherited column helpers whose native meaning is preserved.
     */
    public static function laravelTypes(): iterable
    {
        yield ['char', [12], 'FixedString(12)'];

        foreach (['string', 'tinyText', 'text', 'mediumText', 'longText'] as $method) {
            yield [$method, [], 'String'];
        }

        yield ['string', [12], 'String'];

        foreach (['tinyInteger' => 8, 'smallInteger' => 16, 'mediumInteger' => 32, 'integer' => 32, 'bigInteger' => 64] as $method => $bits) {
            yield [$method, [], 'Int' . $bits];
            yield ['unsigned' . ucfirst($method), [], 'UInt' . $bits];
        }

        yield ['float', [], 'Float64'];
        yield ['float', [24], 'Float32'];
        yield ['float', [25], 'Float64'];
        yield ['double', [], 'Float64'];
        yield ['decimal', [76, 38], 'Decimal(76, 38)'];
        yield ['boolean', [], 'Bool'];
        yield ['enum', [['low', 'high']], "Enum8('low' = 1, 'high' = 2)"];
        yield ['json', [], 'JSON'];
        yield ['jsonb', [], 'JSON'];
        yield ['date', [], 'Date'];
        yield ['dateTime', [0], 'DateTime'];
        yield ['dateTime', [6], 'DateTime64(6)'];
        yield ['dateTimeTz', [0], "DateTime('Europe/Paris')"];
        yield ['dateTimeTz', [3], "DateTime64(3, 'Europe/Paris')"];
        yield ['timestamp', [0], 'DateTime'];
        yield ['timestamp', [6], 'DateTime64(6)'];
        yield ['timestampTz', [0], "DateTime('Europe/Paris')"];
        yield ['timestampTz', [3], "DateTime64(3, 'Europe/Paris')"];
        yield ['time', [0], 'Time'];
        yield ['time', [6], 'Time64(6)'];
        yield ['year', [], 'UInt16'];
        yield ['binary', [], 'String'];
        yield ['binary', [8], 'String'];
        yield ['binary', [8, true], 'FixedString(8)'];
        yield ['uuid', [], 'UUID'];
        yield ['ulid', [], 'FixedString(26)'];
        yield ['ipAddress', [], 'IPv6'];
        yield ['macAddress', [], 'FixedString(17)'];
    }

    public function testNativeTypesAndRawAliasesRemainAvailable(): void
    {
        [$blueprint, $grammar] = $this->schema();

        foreach (SchemaBlueprintTest::nativeColumns() as [$method, $arguments, $type]) {
            $this->assertSame('`value` ' . $type, $grammar->columnSql($blueprint, $blueprint->{$method}('value', ...$arguments)));
        }

        $this->assertSame('`shape` Geometry', $grammar->columnSql($blueprint, $blueprint->column('shape', Type::geometry())));
        $this->assertSame('`value` DOUBLE PRECISION', $grammar->columnSql($blueprint, $blueprint->rawColumn('value', 'DOUBLE PRECISION')));
        $this->assertSame('`payload` JSON(max_dynamic_paths=512)', $grammar->columnSql($blueprint, $blueprint->column('payload', Type::json('max_dynamic_paths=512'))));
    }

    public function testColumnModifiersUseNativeOrderAndLiteralEscaping(): void
    {
        [$blueprint, $grammar] = $this->schema();
        $column = $blueprint->int64('nested.value')->unsigned()->nullable()->lowCardinality()
            ->default(7)->comment("owner's\\value")->codec('Delta', 'ZSTD(3)')->ttl('expires_at')->after('nested.id');

        $this->assertSame(
            "`nested.value` LowCardinality(Nullable(UInt64)) default CAST('7', 'Int64') comment 'owner\\'s\\\\value' codec(Delta, ZSTD(3)) ttl expires_at after `nested.id`",
            $grammar->columnSql($blueprint, $column),
        );

        $blueprint->create();
        $this->assertStringNotContainsString(' after ', $grammar->columnSql($blueprint, $column));
    }

    public function testNativeWrappersAndFluentModifiersComposeWithoutDoubleWrapping(): void
    {
        [$blueprint, $grammar] = $this->schema();
        $column = $blueprint->lowCardinality('label', Type::string())->nullable()->lowCardinality();

        $this->assertSame('`label` LowCardinality(Nullable(String))', $grammar->columnSql($blueprint, $column));
        $column = $blueprint->nullable('count', Type::int64())->unsigned();
        $this->assertSame('`count` Nullable(UInt64)', $grammar->columnSql($blueprint, $column));
    }

    public function testGeneratedExpressionsAndExplicitNullDefaultsRetainTheirMeaning(): void
    {
        [$blueprint, $grammar] = $this->schema();
        $this->assertSame('`value` UInt64 materialized source + 1', $grammar->columnSql($blueprint, $blueprint->uint64('value')->materialized(new Expression('source + 1'))));
        $this->assertSame('`value` UInt64 alias source', $grammar->columnSql($blueprint, $blueprint->uint64('value')->alias('source')));
        $this->assertSame('`value` UInt64 ephemeral', $grammar->columnSql($blueprint, $blueprint->uint64('value')->ephemeral()));
        $this->assertSame('`value` UInt64 ephemeral source', $grammar->columnSql($blueprint, $blueprint->uint64('value')->ephemeral('source')));
        $this->assertSame('`value` Nullable(String) default NULL', $grammar->columnSql($blueprint, $blueprint->string('value')->nullable()->default(null)));
        $this->assertSame('`value` DateTime64(6) default now()', $grammar->columnSql($blueprint, $blueprint->timestamp('value', 6)->useCurrent()));
        $this->assertSame('`value` UInt64 default source + 1', $grammar->columnSql($blueprint, $blueprint->uint64('value')->default(new Expression('source + 1'))));
    }

    public function testNullGeneratedModifiersAreOmittedWithoutDiscardingOtherDefaults(): void
    {
        [$blueprint, $grammar] = $this->schema();
        $blueprint->create();

        foreach (['storedAs', 'virtualAs'] as $modifier) {
            $this->assertSame('`value` String', $grammar->columnSql($blueprint, $blueprint->string('value')->{$modifier}(null)));
            $this->assertSame('`value` DateTime default now()', $grammar->columnSql($blueprint, $blueprint->timestamp('value')->useCurrent()->{$modifier}(null)));
            $this->assertSame('`value` Nullable(String) default NULL', $grammar->columnSql($blueprint, $blueprint->string('value')->nullable()->default(null)->{$modifier}(null)));
            $this->assertSame('`value` String ephemeral', $grammar->columnSql($blueprint, $blueprint->string('value')->ephemeral()->{$modifier}(null)));
        }
    }

    public function testEnumsExpandToEnum16AndRejectDuplicateLabels(): void
    {
        [$blueprint, $grammar] = $this->schema();
        $labels = array_map(static fn (int $index): string => 'label_' . $index, range(1, 128));

        $this->assertStringStartsWith('`value` Enum16(', $grammar->columnSql($blueprint, $blueprint->enum('value', $labels)));
        $this->assertStringContainsString("'label_128' = 128", $grammar->columnSql($blueprint, $blueprint->enum('value', $labels)));

        $this->expectException(InvalidArgumentException::class);
        $grammar->columnSql($blueprint, $blueprint->enum('value', ['same', 'same']));
    }

    #[DataProvider('invalidModifiers')]
    public function testIncompatibleModifiersFailInsteadOfCompilingPartialSemantics(Closure $modify, string $exception): void
    {
        [$blueprint, $grammar] = $this->schema();
        $this->expectException($exception);

        $grammar->columnSql($blueprint, $modify($blueprint->string('value')));
    }

    /**
     * Provide invalid combinations and relational modifiers without native equivalents.
     */
    public static function invalidModifiers(): iterable
    {
        foreach (['autoIncrement' => true, 'from' => 0, 'startingValue' => 0, 'charset' => 'utf8', 'collation' => 'binary', 'invisible' => true, 'generatedAs' => 'sequence', 'always' => true, 'persisted' => true, 'useCurrentOnUpdate' => true, 'instant' => true, 'lock' => 'none'] as $method => $value) {
            yield $method => [fn (ColumnDefinition $column) => $column->{$method}($value), LogicException::class];
        }

        yield [fn (ColumnDefinition $column) => $column->default(null)->ephemeral(), InvalidArgumentException::class];
        yield [fn (ColumnDefinition $column) => $column->materialized('source')->alias('source'), InvalidArgumentException::class];
        yield [fn (ColumnDefinition $column) => $column->default('x')->useCurrent(), InvalidArgumentException::class];
        yield [fn (ColumnDefinition $column) => $column->codec(), InvalidArgumentException::class];
        yield [fn (ColumnDefinition $column) => $column->first()->after('other'), InvalidArgumentException::class];
        yield [fn (ColumnDefinition $column) => $column->unsigned(), LogicException::class];
    }

    /**
     * Use the real literal renderer without opening a transport.
     *
     * @return array{Blueprint, SchemaColumnGrammar}
     */
    protected function schema(): array
    {
        $connection = new Connection(
            ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'timezone' => 'Europe/Paris'],
            null,
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        );
        $grammar = new SchemaColumnGrammar($connection);
        $connection->setSchemaGrammar($grammar);

        return [new Blueprint($connection, 'events'), $grammar];
    }
}

class SchemaColumnGrammar extends Grammar
{
    /**
     * Expose individual column compilation for the grammar's type corpus.
     */
    public function columnSql(Blueprint $blueprint, ColumnDefinition $column): string
    {
        return $this->getColumn($blueprint, $column);
    }
}
