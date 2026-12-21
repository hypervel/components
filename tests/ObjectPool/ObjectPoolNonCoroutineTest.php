<?php

declare(strict_types=1);

namespace Hypervel\Tests\ObjectPool;

use Hypervel\Coroutine\Coroutine;
use Hypervel\ObjectPool\CallbackObjectPool;
use Hypervel\ObjectPool\ObjectPool;
use Hypervel\ObjectPool\PoolOptions;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Event;

class ObjectPoolNonCoroutineTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCloseReleasesOnlyRegisteredObjectsInACoroutineEvenAfterADestructorThrows(bool $deferredFailure): void
    {
        $released = $callbacks = [];
        $failure = new RuntimeException('Close failed');
        $pool = new CallbackObjectPool(
            static function () use (&$released): object {
                return new class($released) {
                    public ?RuntimeException $failure = null;

                    public function __construct(private array &$released)
                    {
                    }

                    public function __destruct()
                    {
                        $this->released[] = Coroutine::inCoroutine();

                        if ($this->failure !== null) {
                            throw $this->failure;
                        }
                    }
                };
            },
            PoolOptions::fromArray([]),
            static function () use (&$callbacks): void {
                $callbacks[] = Coroutine::inCoroutine();
            },
        );
        $first = $pool->borrow();
        $ordinary = $pool->borrow();
        $second = $pool->borrow();
        CoroutineCleanup::register($first);
        CoroutineCleanup::register($second);
        if ($deferredFailure) {
            $second->failure = $failure;
        } else {
            $ordinary->failure = $failure;
        }

        $pool->release($first);
        $pool->release($ordinary);
        $pool->release($second);
        unset($first, $ordinary, $second);

        try {
            $pool->close();
            $this->fail('Expected the destructor failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([false, false, false], $callbacks);
        $this->assertSame([false, true, true], $released);
    }

    #[RunInSeparateProcess]
    public function testDeadlineReleaseRemainsCommittedWhenItsWakeCannotBeCreated(): void
    {
        $pool = $this->createPool();
        $borrowed = $pool->borrow();
        $replacement = null;
        SwooleCoroutine::set(['max_coroutine' => 1]);
        SwooleCoroutine::create(function () use ($pool, &$replacement): void {
            $replacement = $pool->borrow();
        });

        $pool->release($borrowed);
        Event::wait();

        $this->assertSame($borrowed, $replacement);
        $pool->release($replacement);
    }

    #[RunInSeparateProcess]
    public function testDeadlineDiscardRemainsCommittedWhenItsWakeCannotBeCreated(): void
    {
        $pool = $this->createPool();
        $borrowed = $pool->borrow();
        $replacement = null;
        SwooleCoroutine::set(['max_coroutine' => 1]);
        SwooleCoroutine::create(function () use ($pool, &$replacement): void {
            $replacement = $pool->borrow();
        });

        $pool->discard($borrowed);
        Event::wait();

        $this->assertInstanceOf(stdClass::class, $replacement);
        $this->assertNotSame($borrowed, $replacement);
        $pool->release($replacement);
    }

    private function createPool(): NonCoroutineObjectPool
    {
        return new NonCoroutineObjectPool(
            PoolOptions::fromArray([
                'max_objects' => 1,
                'wait_timeout' => 0.001,
            ]),
        );
    }
}

class NonCoroutineObjectPool extends ObjectPool
{
    protected function createObject(): object
    {
        return new stdClass;
    }
}
