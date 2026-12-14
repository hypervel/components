<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Schema\ColumnDefinition;
use Hypervel\Database\Query\Expression;
use Hypervel\Tests\TestCase;

class SchemaColumnDefinitionTest extends TestCase
{
    public function testNativeModifiersRetainTheirValuesAndFluentIdentity(): void
    {
        $column = new ColumnDefinition(['name' => 'occurred_at', 'type' => 'dateTime']);
        $ttl = new Expression('occurred_at + INTERVAL 1 YEAR');

        $this->assertSame($column, $column->lowCardinality()->nullable()->codec('Delta', 'ZSTD(3)')->ttl($ttl));
        $this->assertTrue($column->lowCardinality);
        $this->assertTrue($column->nullable);
        $this->assertSame(['Delta', 'ZSTD(3)'], $column->codec);
        $this->assertSame($ttl, $column->ttl);
        $this->assertSame($column, $column->lowCardinality(false));
        $this->assertFalse($column->lowCardinality);
    }

    public function testNativeGeneratedColumnsShareTheLaravelModifierAttributes(): void
    {
        $expression = new Expression('value + 1');
        $column = new ColumnDefinition;

        $this->assertSame($column, $column->materialized($expression));
        $this->assertSame($expression, $column->storedAs);
        $this->assertSame($column, $column->storedAs('value + 2'));
        $this->assertSame('value + 2', $column->storedAs);

        $this->assertSame($column, $column->alias($expression));
        $this->assertSame($expression, $column->virtualAs);
        $this->assertSame($column, $column->virtualAs('value + 3'));
        $this->assertSame('value + 3', $column->virtualAs);
    }

    public function testEphemeralWithoutAnExpressionRetainsItsExplicitPresence(): void
    {
        $column = new ColumnDefinition;

        $this->assertArrayNotHasKey('ephemeral', $column->getAttributes());
        $this->assertSame($column, $column->ephemeral());
        $this->assertArrayHasKey('ephemeral', $column->getAttributes());
        $this->assertNull($column->getAttributes()['ephemeral']);

        $expression = new Expression('value');
        $this->assertSame($column, $column->ephemeral($expression));
        $this->assertSame($expression, $column->ephemeral);
    }

    public function testCodecCallsReplaceRatherThanAccumulateTheirChain(): void
    {
        $column = new ColumnDefinition;
        $column->codec('Delta', 'ZSTD(3)')->codec('LZ4');

        $this->assertSame(['LZ4'], $column->codec);
    }
}
