<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Concurrency;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Waiter;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function serialize;

class AsyncOperationTest extends TestCase
{
    /**
     * Assert waiting joins deferred owner cleanup before returning or throwing.
     */
    #[DataProvider('completionMessages')]
    public function testWaitJoinsDeferredOwnerCleanup(bool $fails, bool $cancelWait): void
    {
        $operation = new AsyncOperation('operation-1', 'runbook:1');
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $cleanupFinished = false;
        $expected = $fails ? new RuntimeException('operation failed') : CommandResult::success('complete');

        Coroutine::create(function () use ($operation, $cleanupStarted, $releaseCleanup, &$cleanupFinished, $expected): void {
            $operation->runInCoroutine(Coroutine::id());
            Coroutine::defer(function () use ($cleanupStarted, $releaseCleanup, &$cleanupFinished): void {
                $cleanupStarted->push(true);
                $releaseCleanup->pop();
                $cleanupFinished = true;
            });

            if ($expected instanceof Throwable) {
                $operation->fail($expected);

                return;
            }

            $operation->succeed($expected);
        });

        $wait = static function () use ($operation): CommandResult|Throwable {
            try {
                return $operation->wait();
            } catch (Throwable $exception) {
                return $exception;
            }
        };
        $outcome = null;
        $waiter = Coroutine::create(static function () use ($wait, &$outcome): void {
            $outcome = $wait();
        });
        $secondOutcome = null;
        $secondWaiter = Coroutine::create(static function () use ($wait, &$secondOutcome): void {
            $secondOutcome = $wait();
        });

        try {
            $this->assertTrue($cleanupStarted->pop(1.0));
            if ($cancelWait) {
                EngineCoroutine::cancelById($waiter, true);
            }
            $this->assertNull($outcome);
            $this->assertNull($secondOutcome);
            $this->assertFalse($cleanupFinished);
        } finally {
            $releaseCleanup->push(true);
            Coroutine::join([$waiter, $secondWaiter], 1);
            if (Coroutine::exists($secondWaiter)) {
                EngineCoroutine::cancelById($secondWaiter, true);
                Coroutine::join([$secondWaiter], 1);
            }
        }

        $this->assertTrue($cleanupFinished);
        $this->assertSame($expected, $secondOutcome);
        if ($cancelWait) {
            $this->assertInstanceOf(CanceledException::class, $outcome);
        } else {
            $this->assertSame($expected, $outcome);
        }
        $this->assertSame($expected, (new Waiter(1))->wait($wait));
    }

    /**
     * Provide result and exception completion paths.
     *
     * @return array<string, array{bool, bool}>
     */
    public static function completionMessages(): array
    {
        return [
            'result' => [false, false],
            'result after cancellation' => [false, true],
            'exception' => [true, false],
            'exception after cancellation' => [true, true],
        ];
    }

    public function testCancelingAWaitBeforePublicationLeavesTheOperationRunning(): void
    {
        $operation = new AsyncOperation('operation-1');
        $finish = new Channel(1);
        $result = CommandResult::success('complete');
        $owner = Coroutine::create(static function () use ($operation, $finish, $result): void {
            $operation->runInCoroutine(Coroutine::id());
            $finish->pop(1);
            $operation->succeed($result);
        });
        $failure = null;
        $waiter = Coroutine::create(static function () use ($operation, &$failure): void {
            try {
                $operation->wait();
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        try {
            EngineCoroutine::cancelById($waiter, throwException: false);
            Coroutine::join([$waiter], 0.1);
            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertTrue(Coroutine::exists($owner));
        } finally {
            $finish->close();
            Coroutine::joinUninterruptibly([$owner, $waiter], 1);
        }

        $this->assertSame($result, (new Waiter(1))->wait($operation->wait(...)));
    }

    /**
     * Assert live async operations cannot be serialized.
     */
    public function testLiveOperationCannotBeSerialized(): void
    {
        $operation = new AsyncOperation('operation-1', 'runbook:1');

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('Live SSH async operations cannot be serialized.');

        serialize($operation);
    }
}
