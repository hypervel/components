<?php

declare(strict_types=1);

namespace Hypervel\Types\ClickHouse;

use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Expression;

use function PHPStan\Testing\assertType;

/**
 * Preserve native column and table definitions through inherited fluent methods.
 */
function nativeSchemaTypes(Blueprint $table, Builder $schema): void
{
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->string('name')->lowCardinality()->nullable()->codec('ZSTD(3)'));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->integer('count')->unsigned()->default(0)->change());
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->dateTime64('at', precision: 6, timezone: 'UTC')->ttl(new Expression('at + INTERVAL 1 YEAR')));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->column('shape', Type::geometry()));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->array('tags', Type::string()));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->map('labels', Type::string(), Type::string()));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->uint64('computed')->materialized('id + 1'));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->uint64('computed')->alias('id + 1'));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->timestamp('created_at')->useCurrent()->storedAs(null)->change());
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->uint64('computed')->virtualAs(null)->change()->codec('ZSTD(1)'));
    assertType('Hypervel\ClickHouse\Schema\ColumnDefinition', $table->uint64('input')->ephemeral());
    assertType('Hypervel\ClickHouse\Schema\SkipIndexDefinition', $table->skipIndex('labels', 'labels', 'set(100)')->granularity(4));
    assertType('Hypervel\ClickHouse\Schema\Blueprint', $table->onCluster('analytics')->withoutCluster());
    assertType('Hypervel\Support\Collection<int, Hypervel\ClickHouse\Schema\ColumnDefinition>', $table->timestamps());
    assertType('list<Hypervel\ClickHouse\Schema\Metadata\ColumnInfo>', $schema->describeColumns('events'));

    foreach ($schema->describeColumns('events') as $column) {
        assertType('Hypervel\ClickHouse\Types\Type', $column->type);
        assertType('string', $column->defaultKind);
        assertType('string', $column->codec);
        assertType('string', $column->ttl);
    }
}
