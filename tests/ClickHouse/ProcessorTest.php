<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ProcessorTest extends TestCase
{
    #[DataProvider('tableSizes')]
    public function testFrameworkTableSizesNeverOverflow(?string $size, ?int $expected): void
    {
        $row = (object) ['name' => 'events', 'schema' => 'analytics', 'size' => $size, 'engine' => 'MergeTree', 'comment' => 'events'];
        $this->assertSame([[
            'name' => 'events',
            'schema' => 'analytics',
            'schema_qualified_name' => 'analytics.events',
            'size' => $expected,
            'comment' => 'events',
            'collation' => null,
            'engine' => 'MergeTree',
            'partition_of' => null,
        ]], (new Processor(new BinaryJsonDecoder))->processTables([$row]));
        $this->assertSame($size, $row->size);
    }

    /**
     * Provide exact native UInt64 values around PHP's integer boundary.
     */
    public static function tableSizes(): iterable
    {
        yield [null, null];
        yield ['0', 0];
        yield ['42', 42];
        yield ['9223372036854775807', PHP_INT_MAX];
        yield ['9223372036854775808', null];
        yield ['18446744073709551615', null];
    }

    #[DataProvider('columnDeclarations')]
    public function testColumnShapesPreserveTypesDefaultsAndGeneration(string $type, string $kind, string $expression, string $typeName, bool $nullable, ?string $generation): void
    {
        $row = (object) ['name' => 'value', 'type' => $type, 'default_kind' => $kind, 'default_expression' => $expression, 'comment' => 'native'];
        $this->assertSame([[
            'name' => 'value',
            'type' => $type,
            'type_name' => $typeName,
            'collation' => null,
            'nullable' => $nullable,
            'default' => $kind === 'DEFAULT' ? $expression : null,
            'default_literal' => null,
            'auto_increment' => false,
            'comment' => 'native',
            'generation' => $generation === null ? null : ['type' => $generation, 'expression' => $expression],
        ]], (new Processor(new BinaryJsonDecoder))->processColumns([$row]));
    }

    /**
     * Provide independent native nullability and generated-expression forms.
     */
    public static function columnDeclarations(): iterable
    {
        yield ['UInt64', '', '', 'uint64', false, null];
        yield ['LowCardinality(Nullable(String))', 'DEFAULT', 'NULL', 'string', true, null];
        yield ['Array(Nullable(UInt64))', '', '', 'array', false, null];
        yield ['UInt64', 'MATERIALIZED', 'id + 1', 'uint64', false, 'stored'];
        yield ['UInt64', 'ALIAS', 'id + 2', 'uint64', false, 'virtual'];
        yield ['UInt64', 'EPHEMERAL', 'id + 3', 'uint64', false, 'ephemeral'];
    }

    public function testIndexShapesRetainKeyPositionsAndNativeNames(): void
    {
        $this->assertSame([
            ['name' => 'primary', 'columns' => [], 'key_columns' => ['id', null], 'type' => 'sparse', 'unique' => false, 'primary' => true, 'partial' => false],
            ['name' => 'ByRegion', 'columns' => ['odd,name'], 'key_columns' => ['odd,name'], 'type' => 'set', 'unique' => false, 'primary' => false, 'partial' => false],
        ], (new Processor(new BinaryJsonDecoder))->processIndexes([
            (object) ['name' => 'primary', 'key_columns' => ['id', null], 'type' => 'sparse', 'primary' => 1],
            (object) ['name' => 'ByRegion', 'key_columns' => ['odd,name'], 'type' => 'set', 'primary' => 0],
        ]));
    }

    public function testPrimaryKeysWithoutASortingKeyRetainTheirNullIndexType(): void
    {
        $this->assertSame([
            ['name' => 'primary', 'columns' => ['id'], 'key_columns' => ['id'], 'type' => null, 'unique' => false, 'primary' => true, 'partial' => false],
        ], (new Processor(new BinaryJsonDecoder))->processIndexes([
            (object) ['name' => 'primary', 'key_columns' => ['id'], 'type' => null, 'primary' => 1],
        ]));
    }

    public function testSettingsDecodeByNameWithoutLosingFloatTagsOrWideIntegers(): void
    {
        $processor = new Processor(new BinaryJsonDecoder);
        $settings = $processor->processTableSettings('[
            {"name":"whole_float","value":{"field_type":"Float64","value":1}},
            {"name":"integer","value":{"field_type":"UInt64","value":1}},
            {"name":"wide","value":{"field_type":"UInt64","value":18446744073709551615}},
            {"name":"boolean","value":{"field_type":"Bool","value":true}},
            {"name":"nan","value":{"field_type":"Float64","value":"nan"}},
            {"name":"positive","value":{"field_type":"Float64","value":"+Inf"}},
            {"name":"negative","value":{"field_type":"Float64","value":"-Inf"}},
            {"name":"literal","value":{"field_type":"String","value":"+Inf"}},
            {"name":"signed","value":{"field_type":"Int64","value":-42}}
        ]');

        $this->assertSame(1.0, $settings['whole_float']);
        $this->assertSame(1, $settings['integer']);
        $this->assertSame('18446744073709551615', $settings['wide']);
        $this->assertTrue($settings['boolean']);
        $this->assertNan($settings['nan']);
        $this->assertSame(INF, $settings['positive']);
        $this->assertSame(-INF, $settings['negative']);
        $this->assertSame('+Inf', $settings['literal']);
        $this->assertSame(-42, $settings['signed']);
        $this->assertSame([], $processor->processTableSettings(null));
        $this->assertSame([], $processor->processTableSettings('[]'));
        $this->assertSame(['binary' => "\xFF"], $processor->processTableSettings('[{"name":"binary","value":{"field_type":"String","value":"' . "\xFF" . '"}}]'));
    }
}
