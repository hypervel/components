<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\FileStore;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\StackStoreProxy;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;

use function assert;
use function sleep;

final class StackTaggedCacheIntegrationTest extends IndexedRedisCacheTestCase
{
    private ?string $tempDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('StackTaggedCacheIntegrationTest');

        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($this->tempDir);
        $filesystem->makeDirectory($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== null) {
            (new Filesystem)->deleteDirectory($this->tempDir);
        }

        parent::tearDown();
    }

    public function testTaggedWriteIsReadablePlainAndIndexedInRedis(): void
    {
        $stack = $this->stackCache();

        $this->assertTrue($stack->tryPut('stack-key', 'value', 30, tags: ['stack-tag']));

        $this->assertSame('value', $stack->get('stack-key'));
        $this->assertTrue($this->hasForwardField('stack-tag', 'stack-key'));
        $this->assertTrue((bool) $this->redis()->hExists($this->indexBucket('stack-key') . 'r:stack-key', 'stack-tag'));
    }

    public function testTagFlushLeavesOnlyBoundedL1Staleness(): void
    {
        $stack = $this->stackCache(l1Ttl: 1);

        $stack->put('stack-key', 'value', 30, tags: ['stack-tag']);
        $this->assertSame('value', $stack->get('stack-key'));

        $stack->invalidateTags(['stack-tag']);

        $this->assertNull($this->cache()->get('stack-key'));
        $this->assertSame('value', $stack->get('stack-key'));

        sleep(2);

        $this->assertNull($stack->get('stack-key'));
    }

    public function testNonTaggableLayerBelowRedisWouldResurrectFlushedValues(): void
    {
        $stack = new StackStore([
            new StackStoreProxy($this->store()),
            new StackStoreProxy($this->fileStore()),
        ]);

        $this->expectException(NotSupportedException::class);

        $stack->put('key', 'value', 30, tags: ['stack-tag']);
    }

    public function testReadBackfillsL1FromTaggedL2Record(): void
    {
        $file = $this->fileStore();
        $stack = $this->stackCache(file: $file);

        $stack->put('stack-key', 'from-redis', 30, tags: ['stack-tag']);
        $record = $file->get('stack-key');
        $this->assertTrue($file->forget('stack-key'));

        $this->assertSame('from-redis', $stack->get('stack-key'));
        $this->assertSame(['stack-tag'], $record['tags']);
        $this->assertSame($record, $file->get('stack-key'));
    }

    public function testMemoizedTagsReadThroughTheStackAndShareItsPlainKeys(): void
    {
        $file = $this->fileStore();
        $stack = $this->stackCache(file: $file);
        $memoized = new CacheRepository(new MemoizedStore('stack', $stack));

        $stack->put('stack-key', 'from-redis', 30, tags: ['stack-tag']);
        $record = $file->get('stack-key');
        $this->assertTrue($file->forget('stack-key'));

        $this->assertSame('from-redis', $memoized->remember('stack-key', 30, fn (): string => 'unused', tags: ['stack-tag']));
        $this->assertSame(['stack-tag'], $record['tags']);
        $this->assertSame($record, $file->get('stack-key'));

        $stack->put('stack-key', 'plain', 30);

        $this->assertSame('from-redis', $memoized->get('stack-key'));

        $memoized->put('stack-key', 'tagged', 30, tags: ['stack-tag']);

        $this->assertSame('tagged', $memoized->get('stack-key'));
    }

    public function testPlainForgetPreventsTagFlushFromDeletingReusedStackKey(): void
    {
        $stack = $this->stackCache();

        $stack->put('stack-key', 'tagged', 30, tags: ['stack-tag']);

        $stack->forget('stack-key');

        $stack->put('stack-key', 'plain', 30);
        $stack->invalidateTags(['stack-tag']);

        $this->assertSame('plain', $stack->get('stack-key'));
    }

    private function stackCache(?FileStore $file = null, int $l1Ttl = 1): CacheRepository
    {
        return new CacheRepository(new StackStore([
            new StackStoreProxy($file ?? $this->fileStore(), $l1Ttl),
            new StackStoreProxy($this->store()),
        ]));
    }

    private function fileStore(): FileStore
    {
        assert($this->tempDir !== null);

        return new FileStore(new Filesystem, $this->tempDir);
    }
}
