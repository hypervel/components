<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Support\Str;

use function strtolower;

class QueryTerminalTest extends TestCase
{
    public function testEverySelectExplanationModeUsesTheNormalResultEnvelope(): void
    {
        $connection = ClickHouse::connection();
        $table = 'explain_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, label String) ENGINE = MergeTree ORDER BY id");
            $connection->table($table)->insertRows([['id' => 42, 'label' => 'answer']], options: InsertOptions::make()->synchronous());

            foreach (['AST', 'SYNTAX', 'QUERY TREE', 'PLAN', 'PIPELINE', 'ANALYZE', 'ESTIMATE', 'WHATIF'] as $mode) {
                $rows = $connection->table($table)->select('label')->where('id', 42)->timeout(5)->explain($mode);
                $this->assertNotEmpty($rows->all(), $mode);
                $this->assertNotEmpty((array) $rows->first(), $mode);
            }

            $syntax = $connection->table($table)->select('label')->where('id', 42)->explain('SYNTAX', ['oneline' => false]);
            $this->assertCount(1, $syntax);
            $this->assertStringContainsString("\n", $syntax->first()->explain);
            $this->assertStringContainsString('42', $syntax->first()->explain);
            $plan = $connection->table($table)->where('id', 42)->explain(options: ['indexes' => true]);
            $this->assertStringContainsString('PrimaryKey', $plan->pluck('explain')->implode("\n"));
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testTruncateReturnsWithEveryRowRemovedAndCanBeRepeated(): void
    {
        $connection = ClickHouse::connection();
        $table = 'truncate_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64) ENGINE = MergeTree ORDER BY id");
            $connection->table($table)->insertRows([['id' => 1], ['id' => 2]], options: InsertOptions::make()->synchronous());
            $this->assertSame(2, $connection->table($table)->count());
            $connection->table($table)->where('id', 1)->timeout(5)->truncate();
            $this->assertSame(0, $connection->table($table)->count());
            $connection->table($table)->truncate();
            $this->assertSame(0, $connection->table($table)->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
