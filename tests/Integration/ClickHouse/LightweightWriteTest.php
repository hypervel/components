<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;

use function strtolower;

class LightweightWriteTest extends TestCase
{
    public function testUpdatesAndDeletesAreVisibleOnReturnWithCompositeBindings(): void
    {
        $connection = ClickHouse::connection();
        $table = 'lightweight_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64, tags Array(String)) ENGINE = MergeTree ORDER BY id SETTINGS enable_block_number_column = 1, enable_block_offset_column = 1");
            $connection->table($table)->insertRows([
                ['id' => 1, 'score' => 0, 'tags' => ['old']],
                ['id' => 2, 'score' => 0, 'tags' => ['keep']],
            ], options: InsertOptions::make()->synchronous());
            $count = $connection->table($table)->where('tags', ['old'])->settings(['update_sequential_consistency' => 0])->update([
                'tags' => new Collection(['new']),
                'score' => $connection->query()->selectRaw('toUInt64(length(?))', [['first', 'second']]),
            ]);
            $this->assertSame(0, $count);
            $this->assertSame(['new'], $connection->table($table)->where('id', 1)->value('tags'));
            $this->assertSame('2', $connection->table($table)->where('id', 1)->value('score'));
            $this->assertSame(['keep'], $connection->table($table)->where('id', 2)->value('tags'));
            $this->assertSame(0, $connection->table($table)->where('tags', ['new'])->settings(['lightweight_deletes_sync' => 0])->delete());
            $this->assertSame(['2'], $connection->table($table)->pluck('id')->all());
            $this->assertSame(0, $connection->table($table)->update(['score' => new Expression('score + 1')]));
            $this->assertSame('1', $connection->table($table)->value('score'));
            $this->assertSame(0, $connection->table($table)->delete());
            $this->assertSame(0, $connection->table($table)->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testUpdateWithoutHiddenColumnsSurfacesTheServerErrorAndHeavyweightRemainsExplicit(): void
    {
        $connection = ClickHouse::connection();
        $table = 'lightweight_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64) ENGINE = MergeTree ORDER BY id SETTINGS enable_block_number_column = 0, enable_block_offset_column = 0");
            $connection->table($table)->insertRows([['id' => 1, 'score' => 0]], options: InsertOptions::make()->synchronous());

            try {
                $connection->table($table)->update(['score' => 42]);
                $this->fail('Lightweight updates require explicitly enabled hidden columns.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('enable_block_', $exception->getMessage());
            }

            $this->assertSame('0', $connection->table($table)->value('score'));
            $this->assertTrue($connection->table($table)->updateMutation(['score' => 42])->waited());
            $this->assertSame('42', $connection->table($table)->value('score'));
            $connection->table($table)->delete();
            $this->assertSame(0, $connection->table($table)->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testProjectionDeletePolicyRemainsExplicitInsteadOfSilentlyChoosingHeavyweightWork(): void
    {
        $connection = ClickHouse::connection();
        $table = 'lightweight_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64, PROJECTION by_score (SELECT * ORDER BY score)) ENGINE = MergeTree ORDER BY id SETTINGS lightweight_mutation_projection_mode = 'throw'");
            $connection->table($table)->insertRows([['id' => 1, 'score' => 42], ['id' => 2, 'score' => 43]], options: InsertOptions::make()->synchronous());

            try {
                $connection->table($table)->where('id', 1)->delete();
                $this->fail('The driver must not change a projection-backed table policy.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('projection', strtolower($exception->getMessage()));
            }

            $this->assertSame(2, $connection->table($table)->count());
            $this->assertTrue($connection->table($table)->where('id', 1)->deleteMutation()->waited());
            $this->assertSame(['2'], $connection->table($table)->pluck('id')->all());
            $connection->statement("ALTER TABLE {$identifier} MODIFY SETTING lightweight_mutation_projection_mode = 'rebuild'");
            $connection->table($table)->delete();
            $this->assertSame(0, $connection->table($table)->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
