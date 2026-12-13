<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function strtolower;

class SchemaAdministrationTest extends TestCase
{
    #[DataProvider('deduplicationModes')]
    public function testOptimizeRespectsPartitionScopeAndExplicitDeduplication(bool|array|Expression $deduplicate): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'optimize_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('period');
                $table->string('value');
                $table->partitionBy('period');
                $table->orderBy('id');
            });
            $connection->table($table)->insert([
                ['id' => 1, 'period' => 0, 'value' => 'first'],
                ['id' => 1, 'period' => 0, 'value' => 'first'],
                ['id' => 1, 'period' => 0, 'value' => 'second'],
                ['id' => 2, 'period' => 1, 'value' => 'first'],
                ['id' => 2, 'period' => 1, 'value' => 'first'],
                ['id' => 2, 'period' => 1, 'value' => 'second'],
            ]);
            $expected = $deduplicate === true ? 2 : 1;
            $this->assertSame(6, $connection->table($table)->count());
            $schema->optimize($table, partition: 0, final: true, deduplicate: $deduplicate);
            $this->assertSame($expected, $connection->table($table)->where('period', 0)->count());
            $this->assertSame(3, $connection->table($table)->where('period', 1)->count());
            $schema->optimize($table, partition: Partition::id('1'), final: true, deduplicate: $deduplicate);
            $this->assertSame($expected * 2, $connection->table($table)->count());
            $schema->optimize($table, final: true, deduplicate: $deduplicate);
            $this->assertSame($expected * 2, $connection->table($table)->count());
        } finally {
            $schema->dropIfExists($table);
        }
    }

    /**
     * Exercise full-row, explicit-key, and native column-expression deduplication.
     */
    public static function deduplicationModes(): iterable
    {
        yield 'all columns' => [true];
        yield 'selected columns' => [['id', 'period']];
        yield 'column expression' => [new Expression('* EXCEPT value')];
    }

    public function testNamedCollectionValuesCanBeCreatedChangedAndDeleted(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $name = 'collection_' . strtolower(Str::random(16));
        $created = false;

        try {
            $schema->createNamedCollection($name, ['host' => "owner's host", 'port' => 0]);
            $created = true;
            $value = fn (string $key): string => $connection->scalar(
                'select collection[?] from system.named_collections where name = ? settings format_display_secrets_in_show_and_select = 1',
                [$key, $name],
                false,
            );

            $this->assertSame("owner's host", $value('host'));
            $this->assertSame('0', $value('port'));
            $schema->alterNamedCollection($name, ['host' => 'new host', 'nested.key' => 'value'], ['port']);
            $this->assertSame('new host', $value('host'));
            $this->assertSame('value', $value('nested.key'));
            $this->assertSame('', $value('port'));
            $schema->alterNamedCollection($name, [], ['nested.key']);
            $this->assertSame('', $value('nested.key'));
            $schema->dropNamedCollection($name);
            $created = false;
            $this->assertSame('0', $connection->scalar('select count() from system.named_collections where name = ?', [$name], false));
        } finally {
            if ($created) {
                $schema->dropNamedCollection($name);
            }
        }
    }
}
