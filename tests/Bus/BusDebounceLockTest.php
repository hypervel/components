<?php

declare(strict_types=1);

namespace Hypervel\Tests\Bus;

use Hypervel\Bus\DebounceLock;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Engine\Channel;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function Hypervel\Coroutine\parallel;
use function str_ends_with;

class BusDebounceLockTest extends TestCase
{
    use VerifiesDoubles;

    public function testCurrentOwnerMayBeRetrievedWithOneCacheRead(): void
    {
        $cache = new CacheRepository(new ConcurrentDebounceStore);
        $lock = new DebounceLock(CoordinationCache::using($cache));
        $job = new BusDebounceLockJob('entity-1');

        $cache->put(DebounceLock::getKey($job), 'owner-token', 300);

        $this->assertSame('owner-token', $lock->getCurrentOwner($job));
    }

    public function testStaleUpperLayerCannotHideOrDeleteANewerDebounceOwner(): void
    {
        $shared = new WorkerArrayStore;
        $local = new CacheRepository(new StackStore([new WorkerArrayStore, $shared]));
        $remote = new CacheRepository(new StackStore([new WorkerArrayStore, $shared]));
        $job = new class($local) {
            public function __construct(private readonly Cache $cache)
            {
            }

            public function debounceVia(): Cache
            {
                return $this->cache;
            }
        };
        $lock = new DebounceLock(CoordinationCache::make());
        $key = DebounceLock::getKey($job);
        $local->put($key, 'old', 300);
        $remote->put($key, 'new', 300);

        $lock->release($job, 'old');

        $this->assertSame('new', $lock->getCurrentOwner($job));

        $local->put($key . ':first_dispatched_at', 1, 300);
        $remote->put($key . ':first_dispatched_at', now()->getTimestamp(), 300);
        $this->assertFalse($lock->acquire($job, maxWait: 60)['maxWaitExceeded']);
    }

    public function testConcurrentFirstDispatchesDoNotOverwriteTheMaxWaitAnchor(): void
    {
        $store = new ConcurrentDebounceStore;
        $lock = new DebounceLock(CoordinationCache::using(new CacheRepository($store)));

        $results = parallel([
            fn (): array => $lock->acquire(new BusDebounceLockJob('entity-1')),
            fn (): array => $lock->acquire(new BusDebounceLockJob('entity-1')),
        ]);

        $this->assertFalse($results[0]['maxWaitExceeded']);
        $this->assertFalse($results[1]['maxWaitExceeded']);
        $this->assertSame(1, $store->successfulTimestampAdds);
    }

    public function testReleaseProbeFailureDoesNotRemoveEitherDebounceRecord(): void
    {
        $failure = new RuntimeException('Owner probe failed.');
        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')->with('debounce-key')->throws($failure);
        $cache->expects('forget')->never();

        try {
            DebounceLock::releaseOwned($cache, 'debounce-key', 'owner');
            $this->fail('Expected the owner probe failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    #[TestWith([false], 'ordinary cleanup failure')]
    #[TestWith([true], 'wrapped cleanup cancellation')]
    public function testAcquisitionFailureRemainsPrimaryWhenCleanupProbeFails(bool $canceled): void
    {
        $job = new BusDebounceLockJob('entity-1');
        $key = DebounceLock::getKey($job);
        $failure = new RuntimeException('Maximum-wait read failed.');
        $cleanupFailure = new RuntimeException('Cleanup owner probe failed.', previous: $canceled ? new CanceledException : null);
        $cache = Double::for(Cache::class)->strict();
        $cache->expects('put')->with($key, Argument::type('string'), 300)->returns(true);
        $cache->expects('get')->with($key . ':first_dispatched_at')->throws($failure);
        $cache->expects('get')->with($key)->throws($cleanupFailure);
        $cache->expects('forget')->never();

        try {
            (new DebounceLock(CoordinationCache::using($cache)))->acquire($job);
            $this->fail('Expected the maximum-wait read failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $cleanupFailure : $failure, $exception);
        }
    }

    public function testReleasePreservesCancellationFromSecondCleanup(): void
    {
        $failure = new RuntimeException('Cache cleanup failed.', previous: new CanceledException);
        $cache = Double::for(Cache::class)->strict();
        $cache->expects('forget')->with('key')->throws(new RuntimeException('First deletion failed.'));
        $cache->expects('forget')->with('key:first_dispatched_at')->throws($failure);
        $caught = null;

        try {
            DebounceLock::releaseOwned($cache, 'key');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
    }
}

#[DebounceFor(30, maxWait: 60)]
class BusDebounceLockJob
{
    public function __construct(public string $entityId)
    {
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }
}

class ConcurrentDebounceStore extends WorkerArrayStore
{
    public int $successfulTimestampAdds = 0;

    private int $timestampReads = 0;

    private Channel $releaseFirstRead;

    public function __construct()
    {
        parent::__construct();

        $this->releaseFirstRead = new Channel(1);
    }

    public function get(string $key): mixed
    {
        $value = parent::get($key);

        if ($value === null && str_ends_with($key, ':first_dispatched_at')) {
            if (++$this->timestampReads === 1) {
                $this->releaseFirstRead->pop();
            } else {
                $this->releaseFirstRead->push(true);
            }
        }

        return $value;
    }

    public function add(string $key, mixed $value, int $seconds): bool
    {
        if (parent::get($key) !== null) {
            return false;
        }

        parent::put($key, $value, $seconds);

        if (str_ends_with($key, ':first_dispatched_at')) {
            ++$this->successfulTimestampAdds;
        }

        return true;
    }
}
