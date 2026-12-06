<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Concurrency;

use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionProperty;
use Swoole\Coroutine as SwooleCoroutine;

class ConnectionLeaseCreateFailureTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[RunInSeparateProcess]
    public function testCoroutineCreationFailureRestoresPreStartState(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);
        SwooleCoroutine\run(function (): void {
            $heldLease = new ConnectionLeaseCreateFailureTestLease;
            $lease = new ConnectionLease([$heldLease]);

            try {
                $lease->startRefreshing(1);
                $this->fail('Expected coroutine creation to fail.');
            } catch (CoroutineCreateException) {
                $this->assertFalse((new ReflectionProperty($lease, 'refreshing'))->getValue($lease));
                $this->assertNull((new ReflectionProperty($lease, 'refreshChannel'))->getValue($lease));
                $this->assertNull((new ReflectionProperty($lease, 'refreshCompletion'))->getValue($lease));
            } finally {
                $lease->release();
            }

            $this->assertSame(1, $heldLease->releaseAttempts);
        });
    }
}

class ConnectionLeaseCreateFailureTestLease implements RefreshableLease
{
    public int $releaseAttempts = 0;

    /**
     * Release the held test slot.
     */
    public function release(): bool
    {
        ++$this->releaseAttempts;

        return true;
    }

    /**
     * Get the owner identifier of this lease.
     */
    public function owner(): string
    {
        return 'target';
    }

    /**
     * Refresh the held test slot.
     */
    public function refresh(?int $seconds = null): bool
    {
        return true;
    }

    /**
     * Get the fake remaining lifetime.
     */
    public function getRemainingLifetime(): ?float
    {
        return 60.0;
    }
}
