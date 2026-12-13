<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function iterator_to_array;

class ChunkStreamFinalizerTest extends TestCase
{
    public function testTheFinalizerRunsOnceAfterPhysicalProducerExitAndReleasesItsCaptures(): void
    {
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $producerId = null;
        $cleaned = false;
        $calls = 0;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId, &$cleaned): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use (&$cleaned): void {
                Coroutine::sleep(0.001);
                $cleaned = true;
            });
            $push('row');
        }, function () use ($resource, &$producerId, &$cleaned, &$calls): void {
            ++$calls;
            $resource->finalized = true;
            $this->assertTrue($cleaned);
            $this->assertFalse(Coroutine::exists($producerId));
        });
        unset($resource);

        $this->assertNotNull($reference->get());
        $this->assertSame(['row'], iterator_to_array($stream));
        $stream->close();
        $this->assertSame(1, $calls);
        $this->assertNull($reference->get());
    }

    public function testUnstartedCloseReleasesTheFinalizerWithoutInvokingIt(): void
    {
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $calls = 0;
        $stream = new ChunkStream(static function (): void {
            throw new RuntimeException('The producer must stay lazy.');
        }, static function () use ($resource, &$calls): void {
            ++$calls;
            $resource->finalized = true;
        });
        unset($resource);
        $iterator = $stream->getIterator();

        $this->assertNotNull($reference->get());
        $stream->close();
        $stream->close();

        $this->assertSame(0, $calls);
        $this->assertNull($reference->get());
    }

    public function testOverlappingClosersWaitUntilTheOneFinalizerCompletes(): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $outcomes = new Channel(2);
        $producerId = null;
        $calls = 0;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId): void {
            $producerId = Coroutine::id();

            while ($push('row'));
        }, static function () use ($entered, $release, &$calls): void {
            ++$calls;
            $entered->push(true, 5);
            $release->pop(5);
        });
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $close = static function () use ($stream, $outcomes): void {
            try {
                $stream->close();
                $outcomes->push(true, 5);
            } catch (Throwable $exception) {
                $outcomes->push($exception, 5);
            }
        };
        $closers = [];

        try {
            $closers[] = Coroutine::create($close);
            $this->assertTrue($entered->pop(5));
            $this->assertFalse(Coroutine::exists($producerId));
            $closers[] = Coroutine::create($close);
            $this->assertFalse($outcomes->pop(0.001));
            $release->push(true, 0);
            $this->assertTrue($outcomes->pop(5));
            $this->assertTrue($outcomes->pop(5));
            $this->assertSame(1, $calls);
        } finally {
            $release->close();

            foreach ($closers as $closer) {
                if (Coroutine::exists($closer)) {
                    $this->assertTrue(Coroutine::join([$closer], 5));
                }
            }

            $stream->close();
        }
    }

    #[DataProvider('cleanupFailures')]
    public function testCleanupKeepsTheFirstFailureUnlessLaterCleanupIsCanceled(?string $failureClass, string $finalizerType, bool $keepJoinFailure): void
    {
        $failure = $failureClass === null ? null : new $failureClass('Producer join failed.');
        $finalizerFailure = match ($finalizerType) {
            'canceled' => new CanceledException('Control request canceled.'),
            'wrapped' => new RuntimeException('Control cleanup failed.', previous: new CanceledException('Canceled.')),
            'ordinary' => new RuntimeException('Control request failed.'),
        };
        $calls = 0;
        $stream = new class(static function (Closure $push): void {
            while ($push('row'));
        }, static function () use ($finalizerFailure, &$calls): void {
            ++$calls;

            throw $finalizerFailure;
        }, $failure) extends ChunkStream {
            /**
             * Inject a failure after real producer cleanup has finished.
             */
            public function __construct(Closure $producer, Closure $finalizer, protected ?Throwable $joinFailure)
            {
                parent::__construct($producer, $finalizer);
            }

            /**
             * Preserve physical teardown before reporting the selected join failure.
             */
            protected function joinProducer(int $producerId): void
            {
                parent::joinProducer($producerId);

                if ($this->joinFailure !== null) {
                    throw $this->joinFailure;
                }
            }
        };
        $iterator = $stream->getIterator();
        $iterator->rewind();

        try {
            $stream->close();
            $this->fail('The cleanup failure must propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($keepJoinFailure ? $failure : $finalizerFailure, $exception);
        }

        $stream->close();
        $this->assertSame(1, $calls);
    }

    /**
     * Supply join and finalizer failures with their expected precedence.
     */
    public static function cleanupFailures(): iterable
    {
        yield 'successful join' => [null, 'canceled', false];
        yield 'canceled join' => [CanceledException::class, 'canceled', true];
        yield 'rejected join' => [RuntimeException::class, 'canceled', false];
        yield 'wrapped finalizer cancellation' => [RuntimeException::class, 'wrapped', false];
        yield 'ordinary finalizer failure' => [null, 'ordinary', false];
        yield 'two ordinary failures' => [RuntimeException::class, 'ordinary', true];
        yield 'cancellation before ordinary cleanup failure' => [CanceledException::class, 'ordinary', true];
    }

    public function testCancellationWhileJoiningStillRunsTheFinalizerAfterCleanup(): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $outcome = new Channel(1);
        $producerId = null;
        $finalized = false;
        $stream = new ChunkStream(static function (Closure $push) use ($entered, $release, &$producerId): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use ($entered, $release): void {
                $entered->push(true, 5);
                $release->pop(5);
            });

            while ($push('row'));
        }, function () use (&$producerId, &$finalized): void {
            $this->assertFalse(Coroutine::exists($producerId));
            $finalized = true;
        });
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $closer = Coroutine::create(static function () use ($stream, $outcome): void {
            try {
                $stream->close();
                $outcome->push(null, 5);
            } catch (Throwable $exception) {
                $outcome->push($exception, 5);
            }
        });

        try {
            $this->assertTrue($entered->pop(5));
            $this->assertTrue(EngineCoroutine::cancelById($closer, true));
            $release->push(true, 0);
            $this->assertInstanceOf(CanceledException::class, $outcome->pop(5));
            $this->assertTrue($finalized);
        } finally {
            $release->close();

            if (Coroutine::exists($closer)) {
                $this->assertTrue(Coroutine::join([$closer], 5));
            }

            $stream->close();
        }
    }
}
