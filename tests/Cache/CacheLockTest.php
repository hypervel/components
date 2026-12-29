<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Lock;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

class CacheLockTest extends TestCase
{
    public function testGetPreservesCallbackFailureWhenReleaseAlsoFails(): void
    {
        $lock = new FailingReleaseLock;

        try {
            $lock->get(fn () => throw new RuntimeException('callback failure'));

            $this->fail('Expected the callback failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failure', $exception->getMessage());
        }

        $this->assertTrue($lock->released);
    }

    public function testGetPropagatesReleaseFailureAfterSuccessfulCallback(): void
    {
        $lock = new FailingReleaseLock;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('release failure');

        $lock->get(fn () => 'result');
    }

    public function testGetPreservesCallbackCancellationWhenReleaseIsCanceled(): void
    {
        $callbackCancellation = new CanceledException('callback canceled');
        $lock = new FailingReleaseLock(new CanceledException('release canceled'));

        try {
            $lock->get(fn () => throw $callbackCancellation);
            $this->fail('Expected the callback cancellation to be thrown.');
        } catch (CanceledException $exception) {
            $this->assertSame($callbackCancellation, $exception);
        }

        $this->assertTrue($lock->released);
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testGetReleaseCancellationSupersedesOrdinaryCallbackFailure(bool $wrapped): void
    {
        $releaseCancellation = new CanceledException('release canceled');

        if ($wrapped) {
            $releaseCancellation = new RuntimeException('Release cleanup failed.', previous: $releaseCancellation);
        }

        $lock = new FailingReleaseLock($releaseCancellation);

        try {
            $lock->get(fn () => throw new RuntimeException('callback failure'));
            $this->fail('Expected the release cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($releaseCancellation, $exception);
        }
    }

    public function testNegativeLockLifetimeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ArrayStore)->lock('key', -1);
    }

    public function testZeroPollingIntervalIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ArrayStore)->lock('key', 10)->betweenBlockedAttemptsSleepFor(0);
    }

    public function testBlockCanAcquireAtTheDeadlineWithAShorterFinalSleep(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now());
        $store = new ArrayStore;
        $store->lock('key', 2)->get();

        $this->assertTrue($store->lock('key', 2)->betweenBlockedAttemptsSleepFor(750)->block(2));

        Sleep::assertSequence([
            Sleep::for(750)->milliseconds(),
            Sleep::for(750)->milliseconds(),
            Sleep::for(500)->milliseconds(),
        ]);
    }

    public function testBlockPreservesCallbackFailureWhenReleaseAlsoFails(): void
    {
        $lock = new FailingReleaseLock;

        try {
            $lock->block(0, fn () => throw new RuntimeException('callback failure'));

            $this->fail('Expected the callback failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failure', $exception->getMessage());
        }

        $this->assertTrue($lock->released);
    }

    public function testBlockPropagatesReleaseFailureAfterSuccessfulCallback(): void
    {
        $lock = new FailingReleaseLock;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('release failure');

        $lock->block(0, fn () => 'result');
    }

    public function testBlockPreservesCallbackCancellationWhenReleaseIsCanceled(): void
    {
        $callbackCancellation = new CanceledException('callback canceled');
        $lock = new FailingReleaseLock(new CanceledException('release canceled'));

        try {
            $lock->block(0, fn () => throw $callbackCancellation);
            $this->fail('Expected the callback cancellation to be thrown.');
        } catch (CanceledException $exception) {
            $this->assertSame($callbackCancellation, $exception);
        }

        $this->assertTrue($lock->released);
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testBlockReleaseCancellationSupersedesOrdinaryCallbackFailure(bool $wrapped): void
    {
        $releaseCancellation = new CanceledException('release canceled');

        if ($wrapped) {
            $releaseCancellation = new RuntimeException('Release cleanup failed.', previous: $releaseCancellation);
        }

        $lock = new FailingReleaseLock($releaseCancellation);

        try {
            $lock->block(0, fn () => throw new RuntimeException('callback failure'));
            $this->fail('Expected the release cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($releaseCancellation, $exception);
        }
    }
}

class FailingReleaseLock extends Lock
{
    public bool $released = false;

    private Throwable $releaseFailure;

    public function __construct(?Throwable $releaseFailure = null)
    {
        parent::__construct('lock', 10, 'owner');

        $this->releaseFailure = $releaseFailure ?? new RuntimeException('release failure');
    }

    public function acquire(): bool
    {
        return true;
    }

    public function release(): bool
    {
        $this->released = true;

        throw $this->releaseFailure;
    }

    public function forceRelease(): void
    {
    }

    protected function getCurrentOwner(): ?string
    {
        return $this->owner;
    }
}
