<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations\AnyTag;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function in_array;

class ClusterTagIndexTest extends RedisCacheTestCase
{
    #[TestWith(['put', 'setex'])]
    #[TestWith(['forever', 'set'])]
    #[TestWith(['add', 'set'])]
    public function testRefusedValueLeavesThePreviousTagsAlone(string $operation, string $command): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');

        if ($operation !== 'add') {
            $client->expects('smembers')->returns(['old']);
        }
        $client->expects($command)->returns(false);

        $this->assertFalse($this->write($store->tags(['users']), $operation));
    }

    #[TestWith(['put', 'exec'])]
    #[TestWith(['put', 'sadd'])]
    #[TestWith(['forever', 'hash'])]
    #[TestWith(['add', 'registry'])]
    #[TestWith(['putMany', 'hash'])]
    public function testFailedIndexWriteReturnsFalseAfterUpdatingOtherTags(string $operation, string $failure): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');

        if ($operation !== 'add') {
            $client->expects('smembers')->returns([]);
        }
        $client->expects(in_array($operation, ['forever', 'add'], true) ? 'set' : 'setex')->returns(true);
        $client->expects('multi')->returns($client);
        $client->expects('del')->returns($client);
        $client->expects('sadd')->returns($client);
        if ($operation !== 'forever') {
            $client->expects('expire')->returns($client);
        }
        $client->expects('exec')->returns(match ($failure) {
            'exec' => false,
            'sadd' => [1, false, false],
            default => [0, 2, true],
        });
        $client->expects($operation === 'forever' ? 'hset' : 'hsetex')->times(2)->returns($failure === 'hash' ? false : 1, 1);
        $client->expects('zadd')->returns($failure === 'registry' ? false : 0);

        $this->assertFalse($this->write($store->tags(['users', 'admins']), $operation));
    }

    /**
     * Exercise each tagged write through the public cache API.
     */
    private function write(Repository $tags, string $operation): bool
    {
        return match ($operation) {
            'put' => $tags->tryPut('key', 'value', 60),
            'forever' => $tags->tryPut('key', 'value', ttl: null),
            'add' => $tags->add('key', 'value', 60),
            'putMany' => $tags->tryPutMany(['key' => 'value'], 60),
        };
    }

    public function testFailedMembershipDeletionKeepsTheReverseIndexButDeletesTheValue(): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');
        $client->expects('smembers')->returns(['users']);
        $client->expects('hdel')->returns(false);
        $client->expects('del')->with('prefix:key')->returns(1);

        $this->assertFalse($store->forget('key'));
    }

    public function testTouchAndForgetFailWhenRedisCannotReadTheTags(): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');
        $client->expects('expire')->with('prefix:key', 60)->returns(true);
        $client->expects('smembers')->times(2)->returns(false);

        $this->assertFalse($store->touch('key', 60));
        $this->assertFalse($store->forget('key'));
    }

    #[TestWith([false, false])]
    #[TestWith([[-2], true])]
    public function testTouchDistinguishesARefusedExpiryFromAMissingField(array|false $reply, bool $success): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');
        $client->expects('expire')->times(2)->returns(true);
        $client->expects('smembers')->returns(['users']);
        $client->expects('hexpire')->returns($reply);
        $client->expects('zadd')->returns(0);

        $this->assertSame($success, $store->touch('key', 60));
    }
}
