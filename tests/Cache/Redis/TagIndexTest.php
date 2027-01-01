<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis;

use Hypervel\Cache\Redis\TagIndexScripts;
use RedisException;

use function array_chunk;
use function array_map;
use function count;
use function range;

class TagIndexTest extends RedisCacheTestCase
{
    public function testPruningContinuesAfterEmptyPagesAndBoundsOversizedReplies(): void
    {
        $connection = $this->mockConnection();
        $store = $this->createStore($connection, tags: true);
        $registry = 'prefix:_tagged:registry';
        $forward = 'prefix:_tagged:f:users';
        $members = array_map(strval(...), range(0, 299));
        $connection->client()->expects('rawCommand')->with('SSCAN', $registry, '0', 'COUNT', 256)->returns(['8', []]);
        $connection->client()->expects('rawCommand')->with('SSCAN', $registry, '8', 'COUNT', 256)->returns(['0', ['users']]);
        $connection->client()->expects('rawCommand')->with('HSCAN', $forward, '0', 'COUNT', 256, 'NOVALUES')->returns(['5', []]);
        $connection->client()->expects('rawCommand')->with('HSCAN', $forward, '5', 'COUNT', 256, 'NOVALUES')->returns(['0', $members]);

        foreach (array_chunk($members, 256) as $batch) {
            $keys = [$forward];
            foreach ($batch as $member) {
                $keys[] = 'prefix:_tagged:d:' . $member;
                $keys[] = 'prefix:_tagged:r:' . $member;
            }
            $connection->expects('evalWithShaCache')
                ->with(TagIndexScripts::PRUNE, $keys, ['users', ...$batch])
                ->returns(count($batch));
        }
        $connection->expects('evalWithShaCache')
            ->with(TagIndexScripts::DEREGISTER, [$registry, $forward], ['users'])
            ->returns(1);

        $this->assertSame([
            'hashes_scanned' => 1,
            'fields_checked' => 300,
            'orphans_removed' => 300,
            'orphaned_tags_removed' => 1,
        ], $store->flushStaleTags());
    }

    public function testFailedRegistryScanCannotReportSuccessfulPruning(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('rawCommand')->times(2)->returns(['7', []], false);
        $connection->expects('evalWithShaCache')->never();

        $this->expectException(RedisException::class);
        $this->createStore($connection, tags: true)->flushStaleTags();
    }

    public function testIndexedBatchStopsOnFailureWithoutReplayingCompletedWrites(): void
    {
        $connection = $this->mockConnection();
        $connection->expects('evalWithShaCache')->times(2)->returns(1, false);
        $store = $this->createStore($connection, tags: true);

        $this->expectException(RedisException::class);
        $store->putMany(range(0, 599), 60, tags: ['users']);
    }
}
