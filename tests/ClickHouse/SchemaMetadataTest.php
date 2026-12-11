<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\ClickHouse\Schema\Metadata\ColumnInfo;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

class SchemaMetadataTest extends TestCase
{
    use VerifiesDoubles;

    public function testColumnDescriptionsUseOneWriterQueryAndPreserveNativeMetadata(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getConfig')->with('cluster')->returns(null);
        $connection->expects('getSchemaGrammar')->returns(new Grammar($connection));
        $connection->expects('getTablePrefix')->returns('test_');
        $row = (object) [
            'name' => 'labels',
            'type' => 'Map(String, Array(UInt64))',
            'default_type' => 'DEFAULT',
            'default_expression' => 'map()',
            'comment' => 'binary-safe labels',
            'codec_expression' => 'ZSTD(3)',
            'ttl_expression' => '',
        ];
        $connection->expects('selectResult')->with(
            'describe table `other``db`.`test_events`',
            [],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->settings === [
                'describe_include_subcolumns' => 0,
                'describe_include_virtual_columns' => 0,
                'describe_compact_output' => 0,
                'describe_extend_object_types' => 0,
            ]),
        )->returns(new Result(new Collection([$row]), [], 'describe'));

        $columns = (new Builder($connection))->describeColumns('other`db.events');

        $this->assertCount(1, $columns);
        $this->assertInstanceOf(ColumnInfo::class, $columns[0]);
        $this->assertSame('labels', $columns[0]->name);
        $this->assertSame('Map(String, Array(UInt64))', (string) $columns[0]->type);
        $this->assertSame('DEFAULT', $columns[0]->defaultKind);
        $this->assertSame('map()', $columns[0]->defaultExpression);
        $this->assertSame('binary-safe labels', $columns[0]->comment);
        $this->assertSame('ZSTD(3)', $columns[0]->codec);
        $this->assertSame('', $columns[0]->ttl);
    }
}
