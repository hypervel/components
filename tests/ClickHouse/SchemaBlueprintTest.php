<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\ColumnDefinition;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Connection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function lcfirst;

class SchemaBlueprintTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('nativeColumns')]
    public function testNativeHelpersUseTheSharedTypeFactories(string $method, array $arguments, string $declaration): void
    {
        $blueprint = $this->blueprint();
        $column = $blueprint->{$method}('value', ...$arguments);

        $this->assertInstanceOf(ColumnDefinition::class, $column);
        $this->assertSame('value', $column->name);
        $this->assertSame('native', $column->type);
        $this->assertSame($declaration, (string) $column->nativeType);
        $this->assertSame([$column], $blueprint->getColumns());
    }

    /**
     * Provide native helpers without changing inherited Laravel signatures.
     */
    public static function nativeColumns(): iterable
    {
        foreach (['Int8', 'Int16', 'Int32', 'Int64', 'Int128', 'Int256', 'UInt8', 'UInt16', 'UInt32', 'UInt64', 'UInt128', 'UInt256', 'Float32', 'Float64', 'BFloat16', 'Bool', 'Date32', 'IPv4', 'IPv6', 'Nothing', 'Point', 'MultiPoint', 'Ring', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon'] as $type) {
            yield $type => [lcfirst($type), [], $type];
        }

        yield ['fixedString', [16], 'FixedString(16)'];
        yield ['decimal32', [4], 'Decimal32(4)'];
        yield ['decimal64', [8], 'Decimal64(8)'];
        yield ['decimal128', [18], 'Decimal128(18)'];
        yield ['decimal256', [38], 'Decimal256(38)'];
        yield ['dateTime64', [], 'DateTime64(6)'];
        yield ['dateTime64', [3, 'UTC'], "DateTime64(3, 'UTC')"];
        yield ['time64', [], 'Time64(6)'];
        yield ['interval', ['day'], 'IntervalDay'];
        yield ['enum8', [['cold' => -1, 'hot' => 1]], "Enum8('cold' = -1, 'hot' = 1)"];
        yield ['enum16', [['high' => 300]], "Enum16('high' = 300)"];
        yield ['array', [Type::string()], 'Array(String)'];
        yield ['map', [Type::uint64(), Type::array(Type::string())], 'Map(UInt64, Array(String))'];
        yield ['tuple', [['id' => Type::uint64(), 'name' => Type::string()]], 'Tuple(id UInt64, name String)'];
        yield ['nested', [['id' => Type::uint64()]], 'Nested(id UInt64)'];
        yield ['nullable', [Type::string()], 'Nullable(String)'];
        yield ['lowCardinality', [Type::nullable(Type::string())], 'LowCardinality(Nullable(String))'];
        yield ['dynamic', [], 'Dynamic'];
        yield ['dynamic', [32], 'Dynamic(max_types=32)'];
        yield ['variant', [Type::uint64(), Type::string()], 'Variant(UInt64, String)'];
        yield ['qbit', [Type::float32(), 16], 'QBit(Float32, 16)'];
        yield ['aggregateFunction', ['sum', [Type::uint64()]], 'AggregateFunction(sum, UInt64)'];
        yield ['aggregateFunction', ['sum', [Type::uint64()], 1], 'AggregateFunction(1, sum, UInt64)'];
        yield ['simpleAggregateFunction', ['anyLast', [Type::string()]], 'SimpleAggregateFunction(anyLast, String)'];
    }

    public function testCompositionalColumnsRetainTheNativeTypeByIdentity(): void
    {
        $blueprint = $this->blueprint();
        $type = Type::geometry();
        $column = $blueprint->column('shape', $type)->codec('ZSTD(3)');

        $this->assertSame($type, $column->nativeType);
        $this->assertSame(['ZSTD(3)'], $column->codec);
        $this->assertSame(Type::class, $blueprint->column('future', Type::raw('FutureType'))->nativeType::class);
    }

    public function testInheritedHelpersUseTheNativeColumnDefinitionFactory(): void
    {
        $blueprint = $this->blueprint();
        $columns = [
            $blueprint->string('name')->lowCardinality(),
            $blueprint->unsignedBigInteger('id'),
            $blueprint->softDeletes(precision: 6),
            ...$blueprint->timestamps(6),
            $blueprint->rememberToken(),
        ];

        foreach ($columns as $column) {
            $this->assertInstanceOf(ColumnDefinition::class, $column);
            $this->assertSame($column, $column->codec('ZSTD(3)'));
        }

        $this->assertTrue($columns[0]->lowCardinality);
        $this->assertTrue($columns[1]->unsigned);
        $this->assertTrue($columns[2]->nullable);
    }

    #[DataProvider('unsupportedColumns')]
    public function testUnsupportedCompositeHelpersDoNotLeavePartialDefinitions(Closure $define): void
    {
        $blueprint = $this->blueprint();

        try {
            $define($blueprint);
            $this->fail('The unsupported column contract must be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame(LogicException::class, $exception::class);
            $this->assertStringContainsString('ClickHouse', $exception->getMessage());
        }

        $this->assertSame([], $blueprint->getColumns());
        $this->assertSame([], $blueprint->getCommands());
    }

    /**
     * Provide inherited helpers whose constraints cannot be honored.
     */
    public static function unsupportedColumns(): iterable
    {
        foreach (['id', 'increments', 'integerIncrements', 'tinyIncrements', 'smallIncrements', 'mediumIncrements', 'bigIncrements', 'foreignId', 'foreignUuid', 'foreignUlid', 'morphs', 'nullableMorphs', 'numericMorphs', 'nullableNumericMorphs', 'uuidMorphs', 'nullableUuidMorphs', 'ulidMorphs', 'nullableUlidMorphs'] as $method) {
            yield $method => [fn (Blueprint $table) => $table->{$method}('owner')];
        }

        foreach (['foreignIdFor', 'foreignUuidFor', 'foreignUlidFor'] as $method) {
            yield $method => [fn (Blueprint $table) => $table->{$method}('UninstantiableModel')];
        }

        foreach (['integer', 'tinyInteger', 'smallInteger', 'mediumInteger', 'bigInteger', 'unsignedInteger', 'unsignedTinyInteger', 'unsignedSmallInteger', 'unsignedMediumInteger', 'unsignedBigInteger'] as $method) {
            yield $method => [fn (Blueprint $table) => $table->{$method}('id', autoIncrement: true)];
        }

        yield [fn (Blueprint $table) => $table->set('labels', ['a', 'b'])];
        yield [fn (Blueprint $table) => $table->geometry('shape', 'point', 4326)];
        yield [fn (Blueprint $table) => $table->geography('shape')];
        yield [fn (Blueprint $table) => $table->vector('embedding', 128)];
        yield [fn (Blueprint $table) => $table->tsvector('search')];
        yield [fn (Blueprint $table) => $table->timeTz('clock', 3)];
        yield 'partitionByRange' => [fn (Blueprint $table) => $table->partitionByRange('created_at')];
    }

    /**
     * Construct a Blueprint without application boot or database I/O.
     */
    protected function blueprint(): Blueprint
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getConfig')->with('cluster')->returns(null);
        $connection->expects('getSchemaGrammar')->returns(new Grammar($connection));

        return new Blueprint($connection, 'events');
    }
}
