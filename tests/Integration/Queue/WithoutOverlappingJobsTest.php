<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\WithoutOverlappingJobsTest;

use ArgumentCountError;
use Exception;
use Hypervel\Bus\Dispatcher;
use Hypervel\Bus\Queueable;
use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Integration\Queue\QueueTestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function hash;
use function serialize;

class WithoutOverlappingJobsTest extends QueueTestCase
{
    use VerifiesDoubles;

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testOverlapLockRequiresAPositiveLifetime(int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WithoutOverlapping('orders', lockSeconds: $seconds);
    }

    public function testRetryDelayCannotSilentlyReplaceTheLockLifetime(): void
    {
        $this->expectException(ArgumentCountError::class);
        $this->expectExceptionMessage('releaseAfter()');
        // @phpstan-ignore hypervel.extraArguments (verify the runtime rejection of the removed retry parameter)
        new WithoutOverlapping('orders', 10, 180);
    }

    public function testNonOverlappingJobsAreExecuted(): void
    {
        OverlappingTestJob::$handled = false;
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize($command = new OverlappingTestJob),
        ]);

        $this->assertTrue($job->isDeleted());

        $lockKey = (new WithoutOverlapping('', lockSeconds: 180))->getLockKey($command);

        $this->assertTrue(OverlappingTestJob::$handled);
        $this->assertTrue($this->app->make(CacheManager::class)->coordinationStore()->lock($lockKey, 10)->acquire());
    }

    public function testLockIsReleasedOnJobExceptions(): void
    {
        FailedOverlappingTestJob::$handled = false;
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob;

        $this->expectException(Exception::class);

        try {
            $instance->call($job, [
                'command' => serialize($command = new FailedOverlappingTestJob),
            ]);
        } finally {
            $lockKey = (new WithoutOverlapping('', lockSeconds: 180))->getLockKey($command);

            $this->assertTrue(FailedOverlappingTestJob::$handled);
            $this->assertTrue($this->app->make(CacheManager::class)->coordinationStore()->lock($lockKey, 10)->acquire());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLockReleaseFailureDoesNotReplaceTheJobOutcome(bool $jobFails): void
    {
        Exceptions::fake();
        $this->failLockReleaseWith(new RuntimeException('Release failed.'));

        $job = new FakeJob;
        $failure = new Exception('Job failed.');
        if ($jobFails) {
            $this->expectExceptionObject($failure);
        }

        try {
            (new WithoutOverlapping('', lockSeconds: 180))->handle($job, static function () use ($jobFails, $failure): void {
                if ($jobFails) {
                    throw $failure;
                }
            });
        } finally {
            Exceptions::assertReported(RuntimeException::class);
            $this->assertFalse($job->isReleased());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledReleasePreservesTheFirstCancellationAndReportsDisplacedFailures(bool $jobCanceled): void
    {
        Exceptions::fake();
        $failure = $jobCanceled ? new CanceledException('Job canceled.') : new RuntimeException('Job failed.');
        $cancellation = new CanceledException('Release canceled.');
        $this->failLockReleaseWith($cancellation);

        try {
            (new WithoutOverlapping('', lockSeconds: 180))->handle(new FakeJob, static fn () => throw $failure);
            $this->fail('Expected cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($jobCanceled ? $failure : $cancellation, $exception);
        }

        if ($jobCanceled) {
            Exceptions::assertNothingReported();
        } else {
            Exceptions::assertReported(static fn (RuntimeException $reported): bool => $reported === $failure);
        }
    }

    /**
     * Fail the release after the job has acquired its lock.
     */
    private function failLockReleaseWith(Exception $failure): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('get')->returns(true);
        $lock->expects('release')->throws($failure);
        $cache = Double::for(Cache::class)->strict();
        $cache->expects('lock')->with(Argument::type('string'), 180)->returns($lock);
        $factory = Double::for(CacheManager::class)->strict();
        $factory->expects('coordinationStore')->returns($cache);
        $this->app->instance(CacheManager::class, $factory->instance());
    }

    public function testOverlappingJobsAreReleased(): void
    {
        OverlappingTestJob::$handled = false;
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $lockKey = (new WithoutOverlapping('', lockSeconds: 180))->getLockKey($command = new OverlappingTestJob);
        $this->app->make(CacheManager::class)->coordinationStore()->lock($lockKey, 10)->acquire();

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize($command),
        ]);

        $this->assertTrue($job->isReleased());

        $this->assertFalse(OverlappingTestJob::$handled);
    }

    public function testOverlappingJobsCanBeSkipped(): void
    {
        SkipOverlappingTestJob::$handled = false;
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $lockKey = (new WithoutOverlapping('', lockSeconds: 180))->getLockKey($command = new SkipOverlappingTestJob);
        $this->app->make(CacheManager::class)->coordinationStore()->lock($lockKey, 10)->acquire();

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize($command),
        ]);

        $this->assertTrue($job->isDeleted());

        $this->assertFalse(SkipOverlappingTestJob::$handled);
    }

    public function testCanShareKeyAcrossJobs(): void
    {
        OverlappingTestJobWithSharedKeyOne::$handled = false;
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $lockKey = (new WithoutOverlapping('', lockSeconds: 180))->shared()->getLockKey(new OverlappingTestJobWithSharedKeyTwo);
        $this->app->make(CacheManager::class)->coordinationStore()->lock($lockKey, 10)->acquire();

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize(new OverlappingTestJobWithSharedKeyOne),
        ]);

        $this->assertTrue($job->isReleased());

        $this->assertFalse(OverlappingTestJobWithSharedKeyOne::$handled);
    }

    #[WithConfig('cache.stores.overlaps', ['driver' => 'array'])]
    public function testLockIsTakenOnTheNamedStore(): void
    {
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);
        $lockKey = (new WithoutOverlapping('', lockSeconds: 180))->getLockKey($command = new StoreOverlappingTestJob);

        // A lock held on the coordination store does not block a job that names another store.
        $this->app->make(CacheManager::class)->coordinationStore()->lock($lockKey, 10)->acquire();
        StoreOverlappingTestJob::$handled = false;

        $job = Double::for(Job::class)->strict();

        $job->expects('hasFailed')->returns(false);
        $job->expects('isReleased')->times(2)->returns(false);
        $job->expects('isDeletedOrReleased')->returns(false);
        $job->expects('delete');

        $instance->call($job, [
            'command' => serialize($command),
        ]);

        $this->assertTrue(StoreOverlappingTestJob::$handled);

        // The same lock held on the named store releases the job.
        $this->app->get(CacheFactory::class)->store('overlaps')->lock($lockKey, 10)->acquire();
        StoreOverlappingTestJob::$handled = false;

        $job = Double::for(Job::class)->strict();

        $job->expects('release');
        $job->expects('hasFailed')->returns(false);
        $job->expects('isReleased')->times(2)->returns(true);
        $job->expects('isDeletedOrReleased')->returns(true);

        $instance->call($job, [
            'command' => serialize($command),
        ]);

        $this->assertFalse(StoreOverlappingTestJob::$handled);
    }

    public function testGetLock(): void
    {
        $job = new OverlappingTestJob;

        $this->assertSame(
            'hypervel:queue:overlap:' . OverlappingTestJob::class . ':7',
            (new WithoutOverlapping(7, lockSeconds: 180))->getLockKey($job)
        );

        $this->assertSame(
            'hypervel:queue:overlap:7',
            (new WithoutOverlapping(7, lockSeconds: 180))->shared()->getLockKey($job)
        );

        $this->assertSame(
            'hypervel:queue:overlap:' . OverlappingTestJob::class . ':key',
            (new WithoutOverlapping('key', lockSeconds: 180))->getLockKey($job)
        );

        $this->assertSame(
            'hypervel:queue:overlap:key',
            (new WithoutOverlapping('key', lockSeconds: 180))->shared()->getLockKey($job)
        );

        $this->assertSame(
            'prefix:' . OverlappingTestJob::class . ':key',
            (new WithoutOverlapping('key', lockSeconds: 180))->withPrefix('prefix:')->getLockKey($job)
        );

        $this->assertSame(
            'prefix:key',
            (new WithoutOverlapping('key', lockSeconds: 180))->withPrefix('prefix:')->shared()->getLockKey($job)
        );
    }

    public function testGetLockUsesDisplayName(): void
    {
        $job = new OverlappingTestJobWithDisplayName;

        $this->assertSame(
            'hypervel:queue:overlap:' . hash('xxh128', 'App\Actions\WithoutOverlappingTestAction') . ':key',
            (new WithoutOverlapping('key', lockSeconds: 180))->getLockKey($job)
        );

        $this->assertSame(
            'hypervel:queue:overlap:key',
            (new WithoutOverlapping('key', lockSeconds: 180))->shared()->getLockKey($job)
        );

        $this->assertSame(
            'prefix:' . hash('xxh128', 'App\Actions\WithoutOverlappingTestAction') . ':key',
            (new WithoutOverlapping('key', lockSeconds: 180))->withPrefix('prefix:')->getLockKey($job)
        );

        $this->assertSame(
            'prefix:key',
            (new WithoutOverlapping('key', lockSeconds: 180))->withPrefix('prefix:')->shared()->getLockKey($job)
        );

        $this->assertSame(
            'prefix:' . hash('xxh128', 'App\Actions\WithoutOverlappingTestAction') . ':unit',
            (new WithoutOverlapping(UnitCategory::unit, lockSeconds: 180))->withPrefix('prefix:')->getLockKey($job)
        );

        $this->assertSame(
            'prefix:unit',
            (new WithoutOverlapping(UnitCategory::unit, lockSeconds: 180))->withPrefix('prefix:')->shared()->getLockKey($job)
        );

        $this->assertSame(
            'prefix:' . hash('xxh128', 'App\Actions\WithoutOverlappingTestAction') . ':backed',
            (new WithoutOverlapping(BackedCategory::backed, lockSeconds: 180))->withPrefix('prefix:')->getLockKey($job)
        );

        $this->assertSame(
            'prefix:backed',
            (new WithoutOverlapping(BackedCategory::backed, lockSeconds: 180))->withPrefix('prefix:')->shared()->getLockKey($job)
        );

        $this->assertSame(
            'prefix:' . hash('xxh128', 'App\Actions\WithoutOverlappingTestAction') . ':0',
            (new WithoutOverlapping(IntBackedCategory::Zero, lockSeconds: 180))->withPrefix('prefix:')->getLockKey($job)
        );

        $this->assertSame(
            'prefix:0',
            (new WithoutOverlapping(IntBackedCategory::Zero, lockSeconds: 180))->withPrefix('prefix:')->shared()->getLockKey($job)
        );
    }
}

class OverlappingTestJob
{
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;
    }

    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('', lockSeconds: 180)];
    }
}

class SkipOverlappingTestJob extends OverlappingTestJob
{
    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('', lockSeconds: 180))->dontRelease()];
    }
}

class FailedOverlappingTestJob extends OverlappingTestJob
{
    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;

        throw new Exception;
    }
}

class OverlappingTestJobWithSharedKeyOne
{
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;
    }

    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('', lockSeconds: 180))->shared()];
    }
}

class OverlappingTestJobWithSharedKeyTwo
{
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;
    }

    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('', lockSeconds: 180))->shared()];
    }
}

class StoreOverlappingTestJob extends OverlappingTestJob
{
    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('', lockSeconds: 180))->store(OverlapStore::Overlaps)];
    }
}

class OverlappingTestJobWithDisplayName extends OverlappingTestJob
{
    /**
     * Get the job display name.
     */
    public function displayName(): string
    {
        return 'App\Actions\WithoutOverlappingTestAction';
    }
}

enum UnitCategory
{
    case unit;
}

enum BackedCategory: string
{
    case backed = 'backed';
}

enum IntBackedCategory: int
{
    case Zero = 0;
}

enum OverlapStore: string
{
    case Overlaps = 'overlaps';
}
