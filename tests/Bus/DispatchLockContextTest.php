<?php

declare(strict_types=1);

namespace Hypervel\Tests\Bus;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Cache\Repository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Queue\BackgroundQueue;
use Hypervel\Queue\DeferredQueue;
use Hypervel\Queue\SyncQueue;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function get_class;

class DispatchLockContextTest extends TestCase
{
    use VerifiesDoubles;

    public function testReleaseAttemptsBothLocksAndPreservesCancellationFromDebounceCleanup(): void
    {
        $failure = new RuntimeException('Debounce cleanup failed.', previous: new CanceledException);
        $unique = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();
        $unique->expects('lock')->with('unique')->returns($lock);
        $lock->expects('forceRelease')->throws(new RuntimeException('Unique release failed.'));
        $debounce = Double::for(Cache::class)->strict();
        $debounce->expects('get')->with('debounce')->returns('owner');
        $debounce->expects('forget')->with('debounce')->throws($failure);
        $debounce->expects('forget')->with('debounce:first_dispatched_at')->returns(true);
        $job = new DispatchLockContextJob('cleanup');
        DispatchLockContext::registerUnique($job, $unique, null, 'unique', '');
        DispatchLockContext::registerDebounce($job, $debounce, 'debounce', 'owner');
        $caught = null;

        try {
            DispatchLockContext::release($job);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertFalse(DispatchLockContext::has($job));
    }

    public function testMetadataRemainsAvailableUntilTheExactJobIsAccepted(): void
    {
        $cache = new Repository(new WorkerArrayStore, ['store' => 'unique']);
        $registered = new DispatchLockContextJob('registered');
        $other = new DispatchLockContextJob('other');

        $this->assertTrue((new UniqueLock(CoordinationCache::using($cache)))->acquireForDispatch($registered));

        $this->assertNull(DispatchLockContext::peekPayloadMetadata($other));
        $metadata = DispatchLockContext::peekPayloadMetadata($registered);
        $this->assertNotNull($metadata);
        $this->assertNotSame('', $metadata['hypervel:queue:unique:owner']);
        $this->assertSame([
            'hypervel:queue:unique:cache-store' => 'unique',
            'hypervel:queue:unique:key' => 'hypervel:queue:unique:' . DispatchLockContextJob::class . ':registered',
            'hypervel:queue:unique:owner' => $metadata['hypervel:queue:unique:owner'],
        ], $metadata);
        $this->assertSame($metadata, DispatchLockContext::peekPayloadMetadata($registered));

        DispatchLockContext::accept($registered);

        $this->assertNull(DispatchLockContext::peekPayloadMetadata($registered));
    }

    #[DataProvider('uniqueCacheStores')]
    public function testRegistrationPreservesNullableCacheStoreSelection(string $kind, ?string $expectedStore): void
    {
        $container = new Container;
        $container->instance(EventDispatcher::class, new EventsDispatcher($container));
        Container::setInstance($container);
        $defaultCache = new Repository(new WorkerArrayStore, ['store' => 'default']);

        $queue = new DispatchLockContextSyncQueue;
        $queue->setContainer($container);
        $queue->setConnectionName('test');

        $job = match ($kind) {
            'no method' => new DispatchLockContextDefaultCacheJob($kind),
            'null' => new DispatchLockContextNullableCacheJob($kind, null),
            'named' => new DispatchLockContextNullableCacheJob(
                $kind,
                new Repository(new WorkerArrayStore, ['store' => 'unique']),
            ),
            'unnamed' => new DispatchLockContextNullableCacheJob(
                $kind,
                new Repository(new WorkerArrayStore),
            ),
        };

        $metadata = null;
        SyncQueue::createPayloadUsing(function () use (&$metadata): array {
            $metadata = ContextRepository::getInstance()->allHidden();

            return [];
        });

        $this->assertTrue((new UniqueLock(CoordinationCache::using($defaultCache)))->acquireForDispatch($job));
        $queue->push($job);

        $this->assertIsArray($metadata);
        $this->assertSame($expectedStore, $metadata['hypervel:queue:unique:cache-store']);
        $this->assertSame('hypervel:queue:unique:' . get_class($job) . ':' . $kind, $metadata['hypervel:queue:unique:key']);
        $this->assertNotSame('', $metadata['hypervel:queue:unique:owner']);
        $this->assertNull(DispatchLockContext::peekPayloadMetadata($job));

        if ($job instanceof DispatchLockContextNullableCacheJob) {
            $this->assertSame(1, $job->uniqueViaCalls);
        }
    }

    public static function uniqueCacheStores(): array
    {
        return [
            'job without uniqueVia' => ['no method', 'default'],
            'null repository' => ['null', 'default'],
            'named repository' => ['named', 'unique'],
            'unnamed repository' => ['unnamed', null],
        ];
    }

    public function testRegistrationDoesNotRetainTheJob(): void
    {
        $job = new DispatchLockContextJob('released');
        $reference = WeakReference::create($job);

        DispatchLockContext::registerUnique(
            $job,
            new Repository(new WorkerArrayStore, ['store' => 'unique']),
            'unique',
            UniqueLock::getKey($job),
            'owner',
        );

        unset($job);

        $this->assertNull($reference->get());
    }

    public function testStaleDispatchReleaseCannotRemoveNewerOwnersLock(): void
    {
        $cache = new Repository(new WorkerArrayStore, ['store' => 'unique']);
        $lock = new UniqueLock(CoordinationCache::using($cache));
        $first = new DispatchLockContextDefaultCacheJob('shared');
        $second = new DispatchLockContextDefaultCacheJob('shared');
        $key = UniqueLock::getKey($first);

        $this->assertTrue($lock->acquireForDispatch($first));
        $firstMetadata = DispatchLockContext::peekPayloadMetadata($first);
        $this->assertNotNull($firstMetadata);
        $this->assertNotSame('', $firstMetadata['hypervel:queue:unique:owner']);

        UniqueLock::releaseOwned(
            $cache,
            $key,
            $firstMetadata['hypervel:queue:unique:owner'],
        );

        $this->assertTrue($lock->acquireForDispatch($second));
        $secondMetadata = DispatchLockContext::peekPayloadMetadata($second);
        $this->assertNotNull($secondMetadata);
        $this->assertNotSame('', $secondMetadata['hypervel:queue:unique:owner']);
        $this->assertNotSame(
            $firstMetadata['hypervel:queue:unique:owner'],
            $secondMetadata['hypervel:queue:unique:owner'],
        );

        DispatchLockContext::release($first);

        $secondLock = $cache->restoreLock($key, $secondMetadata['hypervel:queue:unique:owner']);
        $this->assertTrue($secondLock->isOwnedByCurrentProcess());

        DispatchLockContext::release($second);

        $this->assertFalse($secondLock->isLocked());
    }

    #[DataProvider('afterCommitPayloadBuilders')]
    public function testMetadataSurvivesUntilAfterCommitPayloadCreation(string $queueClass, bool $delayed): void
    {
        $container = new Container;
        $container->instance(Cache::class, Double::for(Cache::class)->strict());
        $container->instance(ContainerContract::class, $container);
        $container->instance(EventDispatcher::class, new EventsDispatcher($container));
        Container::setInstance($container);

        $transactionManager = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactionManager->expects('hasApplicableTransaction')->with(null)->returns(true);
        $transactionManager->expects('addCallback')
            ->resolves(fn (callable $callback) => $callback());
        $transactionManager->expects('addCallbackForRollback')->returns(null);
        $container->instance('db.transactions', $transactionManager);

        $metadata = null;
        SyncQueue::createPayloadUsing(function () use (&$metadata): array {
            $metadata = ContextRepository::getInstance()->allHidden();

            return [];
        });

        /** @var SyncQueue $queue */
        $queue = new $queueClass;
        $queue->setContainer($container);
        $queue->setConnectionName('test');

        $job = new DispatchLockContextJob('after-commit');
        DispatchLockContext::registerUnique(
            $job,
            new Repository(new WorkerArrayStore, ['store' => 'unique']),
            'unique',
            UniqueLock::getKey($job),
            'owner',
        );

        $result = $delayed
            ? $queue->later(5, $job)
            : $queue->push($job);

        $this->assertNull($result);
        $this->assertSame([
            'hypervel:queue:unique:cache-store' => 'unique',
            'hypervel:queue:unique:key' => 'hypervel:queue:unique:' . DispatchLockContextJob::class . ':after-commit',
            'hypervel:queue:unique:owner' => 'owner',
        ], $metadata);
        $this->assertNull(DispatchLockContext::peekPayloadMetadata($job));
    }

    public static function afterCommitPayloadBuilders(): array
    {
        return [
            'sync push' => [DispatchLockContextSyncQueue::class, false],
            'background push' => [DispatchLockContextBackgroundQueue::class, false],
            'deferred push' => [DispatchLockContextDeferredQueue::class, false],
            'background later' => [DispatchLockContextBackgroundQueue::class, true],
            'deferred later' => [DispatchLockContextDeferredQueue::class, true],
        ];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedQueueReacquisitionReleasesOwnedLocks(bool $cleanupThrows): void
    {
        $container = new Container;
        $transactions = new DatabaseTransactionsManager;
        $container->instance('db.transactions', $transactions);
        $container->instance(EventDispatcher::class, new EventsDispatcher($container));
        Container::setInstance($container);
        $queue = new SyncQueue(true);
        $queue->setContainer($container);
        $queue->setConnectionName('test');
        $failure = $cleanupThrows ? new CanceledException : new RuntimeException('Queue unavailable.');
        $cleanupFailure = new RuntimeException('Lock cleanup failed.');

        if ($cleanupThrows) {
            DispatchLockContext::captureReleaseContextUsing(static fn () => static function (Closure $release) use ($cleanupFailure): void {
                $release();
                throw $cleanupFailure;
            });
        }

        $cache = new Repository(new WorkerArrayStore);
        $job = new DispatchLockContextDefaultCacheJob('failed-reacquisition');
        $this->assertTrue((new UniqueLock(CoordinationCache::using($cache)))->acquireForDispatch($job));
        $lock = $cache->lock(UniqueLock::getKey($job));
        $queue->setAfterCommitDispatcher(static fn () => throw $failure);

        $transactions->begin('default', 1);
        $queue->push($job);
        $this->assertTrue($lock->isLocked());

        try {
            $transactions->commit('default', 1, 0);
            $this->fail('Expected the deferred queue failure.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanupThrows ? $cleanupFailure : $failure, $exception);
            if ($cleanupThrows) {
                $this->assertSame($failure, $exception->getPrevious());
            }
        }

        $this->assertFalse($lock->isLocked());
        $this->assertFalse(DispatchLockContext::has($job));
    }
}

class DispatchLockContextJob implements ShouldBeUnique
{
    public bool $afterCommit = true;

    public function __construct(
        public string $id
    ) {
    }

    public function uniqueId(): string
    {
        return $this->id;
    }

    public function uniqueVia(): Repository
    {
        return new Repository(new WorkerArrayStore, ['store' => 'unique']);
    }
}

class DispatchLockContextDefaultCacheJob implements ShouldBeUnique
{
    public function __construct(
        public string $id
    ) {
    }

    public function uniqueId(): string
    {
        return $this->id;
    }
}

class DispatchLockContextNullableCacheJob implements ShouldBeUnique
{
    public int $uniqueViaCalls = 0;

    public function __construct(
        public string $id,
        private ?Repository $cache,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->id;
    }

    public function uniqueVia(): ?Repository
    {
        ++$this->uniqueViaCalls;

        return $this->cache;
    }
}

class DispatchLockContextSyncQueue extends SyncQueue
{
    protected function executePayload(string $payload, ?string $queue = null): int
    {
        return 0;
    }
}

class DispatchLockContextBackgroundQueue extends BackgroundQueue
{
    protected function executePayload(string $payload, ?string $queue = null): int
    {
        return 0;
    }

    protected function scheduleTimer(DateInterval|DateTimeInterface|int $delay, string $payload, ?string $queue, ?array $snapshot): int
    {
        return 1;
    }
}

class DispatchLockContextDeferredQueue extends DeferredQueue
{
    protected function executePayload(string $payload, ?string $queue = null): int
    {
        return 0;
    }

    protected function scheduleTimer(DateInterval|DateTimeInterface|int $delay, string $payload, ?string $queue, ?array $snapshot): int
    {
        return 1;
    }
}
