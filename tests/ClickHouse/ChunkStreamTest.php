<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Generator;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\PacketReader;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function array_filter;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function iterator_to_array;
use function max;
use function memory_get_usage;
use function str_repeat;
use function strlen;

class ChunkStreamTest extends TestCase
{
    use VerifiesDoubles;

    public function testProducerStartsOnlyOnFirstAdvance(): void
    {
        $producerId = null;
        $stream = new ChunkStream(function (Closure $push) use (&$producerId): void {
            $producerId = Coroutine::id();
            $push('first');
        });
        $iterator = $stream->getIterator();

        $this->assertNull($producerId);

        $iterator->rewind();

        $this->assertIsInt($producerId);
        $this->assertNotSame(Coroutine::id(), $producerId);
        $this->assertSame('first', $iterator->current());

        $iterator->next();

        $this->assertFalse($iterator->valid());
        $this->assertFalse(Coroutine::exists($producerId));
    }

    public function testClosingAnUnstartedIteratorDoesNotRunItsProducer(): void
    {
        $started = false;
        $stream = new ChunkStream(function () use (&$started): void {
            $started = true;
        });
        $iterator = $stream->getIterator();
        $stream->close();

        try {
            iterator_to_array($iterator);
            $this->fail('A closed iterator must not report normal exhaustion.');
        } catch (StreamClosedException $exception) {
            $this->assertSame('The ClickHouse response stream is closed.', $exception->getMessage());
        }

        $this->assertFalse($started);
    }

    public function testAnUnstartedStreamReleasesItsProducerOnClose(): void
    {
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $stream = new ChunkStream(static function () use ($resource): void {
            $resource->used = true;
        });
        unset($resource);

        $this->assertNotNull($reference->get());

        $stream->close();
        $stream->close();

        $this->assertNull($reference->get());
    }

    public function testChunksAreBinarySafeAndEmptyWritesDoNotYield(): void
    {
        $stream = new ChunkStream(static function (Closure $push): void {
            $push('');
            $push("\0\xff\n");
            $push('0');
            $push('');
            $push('last');
        });

        $this->assertSame(["\0\xff\n", '0', 'last'], iterator_to_array($stream));
    }

    public function testAnEmptyProducerCompletesWithoutYielding(): void
    {
        $stream = new ChunkStream(static function (): void {
        });

        $this->assertSame([], iterator_to_array($stream));
    }

    public function testOnlyOneIteratorCanBeAcquired(): void
    {
        $stream = new ChunkStream(static function (): void {
        });
        $stream->getIterator();

        $this->expectException(LogicException::class);
        $stream->getIterator();
    }

    public function testAClosedStreamCannotBeIterated(): void
    {
        $stream = new ChunkStream(static function (): void {
        });
        $stream->close();

        $this->expectException(LogicException::class);
        $stream->getIterator();
    }

    public function testBackpressureBoundsTheProducerWhenTheConsumerStopsAdvancing(): void
    {
        $produced = 0;
        $producerId = null;
        $stream = new ChunkStream(static function (Closure $push) use (&$produced, &$producerId): void {
            $producerId = Coroutine::id();

            for ($index = 0; $index < 1_000; ++$index) {
                if (! $push((string) $index)) {
                    return;
                }

                ++$produced;
            }
        });
        $iterator = $stream->getIterator();

        try {
            $iterator->rewind();

            $this->assertSame('0', $iterator->current());
            $this->assertGreaterThanOrEqual(8, $produced);
            $this->assertLessThanOrEqual(9, $produced);
            $this->assertTrue(Coroutine::exists($producerId));
        } finally {
            $stream->close();
        }

        $this->assertFalse(Coroutine::exists($producerId));
    }

    public function testEarlyBreakClosesTheProducerWhileTheStreamIsRetained(): void
    {
        $producerId = null;
        $cleanedUp = false;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId, &$cleanedUp): void {
            $producerId = Coroutine::id();

            try {
                while ($push('row'));
            } finally {
                $cleanedUp = true;
            }
        });

        foreach ($stream as $chunk) {
            $this->assertSame('row', $chunk);
            break;
        }

        $this->assertTrue($cleanedUp);
        $this->assertFalse(Coroutine::exists($producerId));
        $stream->close();
    }

    public function testExplicitCloseStopsAProducerWhileItsIteratorIsRetained(): void
    {
        $producerId = null;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId): void {
            $producerId = Coroutine::id();
            $push('first');
            Coroutine::sleep(10);
        });
        $iterator = $stream->getIterator();
        $iterator->rewind();

        $stream->close();
        $stream->close();

        $this->assertFalse(Coroutine::exists($producerId));

        $this->expectException(StreamClosedException::class);
        $iterator->next();
    }

    public function testConsumerExceptionsRemainUnchangedAndCloseTheProducer(): void
    {
        $failure = new RuntimeException('consumer failed');
        $producerId = null;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId): void {
            $producerId = Coroutine::id();

            while ($push('row'));
        });

        try {
            foreach ($stream as $chunk) {
                throw $failure;
            }

            $this->fail('The consumer exception should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertFalse(Coroutine::exists($producerId));
    }

    public function testExplicitCloseReleasesQueuedChunksWhileTheIteratorIsRetained(): void
    {
        $stream = new class(static function (Closure $push): void {
            while ($push(str_repeat('x', 65_536)));
        }) extends ChunkStream {
            /**
             * Observe channel ownership without retaining its queued chunks.
             */
            public function channelReference(): WeakReference
            {
                return WeakReference::create($this->channel);
            }
        };
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $reference = $stream->channelReference();

        $this->assertGreaterThan(0, $reference->get()->length());
        $stream->close();

        $this->assertNull($reference->get());
        $this->assertSame(str_repeat('x', 65_536), $iterator->current());
    }

    #[TestWith([null])]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testConcurrentCloseCallsBothWaitForTheSameProducer(?bool $releaseFailureCarriesCancellation): void
    {
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $outcome = new Channel(2);
        $producerId = null;
        $stream = new ChunkStream(static function (Closure $push) use ($cleanupStarted, $releaseCleanup, &$producerId): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use ($cleanupStarted, $releaseCleanup): void {
                $cleanupStarted->push(true);
                $releaseCleanup->pop();
            });
            $push('first');
            Coroutine::sleep(10);
        });
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $failure = new RuntimeException('Idle release failed.', previous: $releaseFailureCarriesCancellation ? new CanceledException('Closer canceled.') : null);
        $lease = Double::for(ConnectionLease::class)->strict();
        if ($releaseFailureCarriesCancellation !== null) {
            $lease->expects('releaseIfIdle')->throws($failure);
        }
        $close = static function (bool $failRelease = false) use ($stream, $outcome, $lease): void {
            if ($failRelease) {
                $leaseState = new ConnectionLeaseState;
                $leaseState->leases['clickhouse'] = $lease;
                CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $leaseState);
            }
            try {
                $stream->close();
                $outcome->push(true);
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        };
        $closers = [Coroutine::create($close)];

        try {
            $this->assertTrue($cleanupStarted->pop(1));
            $closers[] = Coroutine::create(static fn () => $close($releaseFailureCarriesCancellation !== null));

            $this->assertFalse($outcome->pop(0.001));
            $this->assertTrue(Coroutine::exists($producerId));
        } finally {
            $releaseCleanup->push(true);
            Coroutine::join($closers);
            $stream->close();
        }

        $results = [$outcome->pop(1), $outcome->pop(1)];
        $this->assertContains(true, $results);
        if ($releaseFailureCarriesCancellation !== null) {
            $this->assertContains($failure, $results);
        } else {
            $this->assertSame([true, true], $results);
        }
        $this->assertFalse(Coroutine::exists($producerId));
    }

    #[DataProvider('externalCloseStates')]
    public function testExternalCloseUnwindsTheConsumerOnlyAfterProducerCleanup(
        bool $consumerWorking,
        ?bool $cancelConsumerWithException = null,
    ): void {
        $ready = new Channel(1);
        $releaseConsumer = new Channel(1);
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $outcomes = new Channel(2);
        $producerId = null;
        $received = [];
        $stream = new ChunkStream(static function (Closure $push) use (
            $consumerWorking,
            $ready,
            $cleanupStarted,
            $releaseCleanup,
            &$producerId,
        ): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use ($cleanupStarted, $releaseCleanup): void {
                $cleanupStarted->push(true);
                $releaseCleanup->pop();
            });

            if ($consumerWorking) {
                $push('first');
            } else {
                $ready->push(true);
            }

            Coroutine::sleep(10);
        });
        $coroutines = [Coroutine::create(static function () use (
            $stream,
            $ready,
            $releaseConsumer,
            $outcomes,
            &$received,
            &$producerId,
        ): void {
            $failure = null;

            try {
                foreach ($stream as $chunk) {
                    $received[] = $chunk;
                    $ready->push(true);
                    $releaseConsumer->pop();
                }
            } catch (Throwable $exception) {
                $failure = $exception;
            }

            $outcomes->push(['consumer', $failure, Coroutine::exists($producerId)]);
        })];

        try {
            $this->assertTrue($ready->pop(1));
            $coroutines[] = Coroutine::create(static function () use ($stream, $outcomes, &$producerId): void {
                $failure = null;

                try {
                    $stream->close();
                } catch (Throwable $exception) {
                    $failure = $exception;
                }

                $outcomes->push(['closer', $failure, Coroutine::exists($producerId)]);
            });

            $this->assertTrue($cleanupStarted->pop(1));
            $releaseConsumer->close();

            if ($cancelConsumerWithException !== null) {
                EngineCoroutine::cancelById($coroutines[0], throwException: $cancelConsumerWithException);
            }

            $this->assertFalse($outcomes->pop(0.001));
            $this->assertTrue(Coroutine::exists($producerId));
        } finally {
            $releaseConsumer->close();
            $releaseCleanup->close();
            Coroutine::join($coroutines);
            $stream->close();
        }

        $failures = [];

        for ($index = 0; $index < 2; ++$index) {
            [$role, $failure, $producerExists] = $outcomes->pop(1);
            $failures[$role] = $failure;
            $this->assertFalse($producerExists);
        }

        $this->assertNull($failures['closer']);
        $this->assertInstanceOf(
            $cancelConsumerWithException === null ? StreamClosedException::class : CanceledException::class,
            $failures['consumer'],
        );
        $this->assertSame($consumerWorking ? ['first'] : [], $received);
    }

    /**
     * Provide external closure and cancellation while the consumer awaits cleanup.
     */
    public static function externalCloseStates(): iterable
    {
        yield 'waiting for a chunk' => [false];
        yield 'working on a chunk' => [true];
        yield 'consumer channel cancellation during cleanup' => [false, false];
        yield 'consumer exception cancellation during cleanup' => [false, true];
    }

    #[DataProvider('unfinishedPacketTails')]
    public function testClosingUnfinishedPacketsDoesNotFinalizeTheResponse(string $tail): void
    {
        $ready = new Channel(1);
        $outcome = new Channel(1);
        $producerId = null;
        $response = new Response('query');
        $response->endpoint = 'http://localhost:8123/';
        $reader = new PacketReader($response, new BinaryJsonDecoder, new ValueDecoder, new Request('SELECT id', 'SELECT id'));
        $stream = new ChunkStream(static function (Closure $push) use ($tail, $ready, &$producerId): void {
            $producerId = Coroutine::id();
            $push('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . $tail);
            $ready->push(true);
            Coroutine::sleep(10);
        });
        $consumerId = Coroutine::create(static function () use ($reader, $stream, $outcome): void {
            try {
                iterator_to_array($reader->read($stream));
                $outcome->push(null);
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        });

        try {
            $this->assertTrue($ready->pop(1));
        } finally {
            $stream->close();
            Coroutine::join([$consumerId]);
        }

        $this->assertInstanceOf(StreamClosedException::class, $outcome->pop(1));
        $this->assertFalse($response->completed);
        $this->assertNull($response->extremes);
        $this->assertFalse(Coroutine::exists($producerId));
    }

    /**
     * Provide incomplete response states that ordinary EOF would reject.
     */
    public static function unfinishedPacketTails(): iterable
    {
        yield 'partial record' => ['{"row":['];
        yield 'missing maximum' => ['{"min":["1"]}' . "\n"];
    }

    public function testQueuedChunksAreDrainedBeforeTheOriginalProducerException(): void
    {
        $failure = new RuntimeException('producer failed');
        $received = [];
        $stream = new ChunkStream(static function (Closure $push) use ($failure): void {
            $push('first');
            $push('second');

            throw $failure;
        });

        try {
            foreach ($stream as $chunk) {
                $received[] = $chunk;
            }

            $this->fail('The producer exception should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(['first', 'second'], $received);
    }

    public function testProducerCleanupFailureDoesNotCancelTheConsumer(): void
    {
        $failure = new RuntimeException('cleanup failed', previous: new CanceledException('producer canceled'));
        $stream = new ChunkStream(static function () use ($failure): void {
            throw $failure;
        });

        try {
            iterator_to_array($stream);
            $this->fail('The producer failure should propagate.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertFalse(Coroutine::causedByCancellation($exception));
        }
    }

    public function testStartupCancellationClosesTheChannelAndFailsTheConsumer(): void
    {
        $cancellation = new CanceledException('startup canceled');
        $started = false;
        $stream = new ChunkStream(static function () use (&$started): void {
            $started = true;
        });
        Coroutine::afterCreated(static function () use ($cancellation): void {
            throw $cancellation;
        });

        try {
            iterator_to_array($stream);
            $this->fail('The startup cancellation should propagate.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cancellation, $exception->getPrevious());
            $this->assertFalse($started);
        } finally {
            $stream->close();
        }
    }

    public function testNormalExhaustionWaitsForDeferredProducerCleanup(): void
    {
        $producerId = null;
        $cleanedUp = false;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId, &$cleanedUp): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use (&$cleanedUp): void {
                Coroutine::sleep(0.001);
                $cleanedUp = true;
            });
            $push('row');
        });

        $this->assertSame(['row'], iterator_to_array($stream));
        $this->assertTrue($cleanedUp);
        $this->assertFalse(Coroutine::exists($producerId));
    }

    public function testEarlyCloseWaitsForDeferredProducerCleanup(): void
    {
        $producerId = null;
        $cleanedUp = false;
        $stream = new ChunkStream(static function (Closure $push) use (&$producerId, &$cleanedUp): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use (&$cleanedUp): void {
                Coroutine::sleep(0.001);
                $cleanedUp = true;
            });
            $push('row');
            Coroutine::sleep(10);
        });

        foreach ($stream as $chunk) {
            break;
        }

        $this->assertTrue($cleanedUp);
        $this->assertFalse(Coroutine::exists($producerId));
    }

    #[DataProvider('cancellationModes')]
    public function testConsumerCancellationStopsTheProducer(bool $throwException): void
    {
        $ready = new Channel(1);
        $outcome = new Channel(1);
        $producerId = null;
        $ownerId = Coroutine::create(static function () use ($ready, $outcome, &$producerId): void {
            $stream = new ChunkStream(static function () use ($ready, &$producerId): void {
                $producerId = Coroutine::id();
                $ready->push(true);
                Coroutine::sleep(10);
            });

            try {
                iterator_to_array($stream);
                $outcome->push(null);
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        });

        try {
            $this->assertTrue($ready->pop(1));
            EngineCoroutine::cancelById($ownerId, throwException: $throwException);
            Coroutine::join([$ownerId], 1);
            $this->assertFalse(Coroutine::exists($ownerId));
        } finally {
            if (Coroutine::exists($ownerId)) {
                EngineCoroutine::cancelById($ownerId);
                Coroutine::join([$ownerId], 1);
            }
        }

        $this->assertInstanceOf(CanceledException::class, $outcome->pop(1));
        $this->assertFalse(Coroutine::exists($producerId));
    }

    #[DataProvider('cancellationModes')]
    public function testCancellationWhileTheConsumerAdvancesAnUploadStopsTheProducer(bool $throwException): void
    {
        $advancing = new Channel(1);
        $outcome = new Channel(1);
        $producerId = null;
        $sourceOwner = null;
        $sourceClosed = false;
        $ownerId = Coroutine::create(static function () use ($advancing, $outcome, &$producerId, &$sourceOwner, &$sourceClosed): void {
            $blocker = new Channel(1);
            $upload = (static function () use ($advancing, $blocker, &$sourceOwner, &$sourceClosed): Generator {
                try {
                    yield str_repeat('a', 65536);
                    $sourceOwner = Coroutine::id();
                    $advancing->push(true);

                    // A cooperative source wait, such as a database query, observes the cancellation.
                    if ($blocker->pop(10) === false && $blocker->wasCanceled()) {
                        throw new CanceledException('The upload source was canceled.');
                    }

                    yield 'unreachable';
                } finally {
                    $sourceClosed = true;
                }
            })();
            $stream = new ChunkStream(static function (Closure $push, ?UploadReader $reader) use (&$producerId): void {
                $producerId = Coroutine::id();

                while ($reader->read(65536) !== '');
            }, upload: $upload);

            try {
                iterator_to_array($stream);
                $outcome->push(null);
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        });

        try {
            $this->assertTrue($advancing->pop(1));
            EngineCoroutine::cancelById($ownerId, throwException: $throwException);
            Coroutine::join([$ownerId], 1);
            $this->assertFalse(Coroutine::exists($ownerId));
        } finally {
            if (Coroutine::exists($ownerId)) {
                EngineCoroutine::cancelById($ownerId);
                Coroutine::join([$ownerId], 1);
            }
        }

        $this->assertInstanceOf(CanceledException::class, $outcome->pop(1));
        $this->assertSame($ownerId, $sourceOwner);
        $this->assertTrue($sourceClosed);
        $this->assertFalse(Coroutine::exists($producerId));
    }

    #[DataProvider('uploadCleanupFailures')]
    public function testUploadSourceCleanupFailuresKeepTheOriginalFailure(string $case): void
    {
        $demanded = new Channel(1);
        $outcome = new Channel(1);
        $sourceClosed = false;
        $failure = new RuntimeException('The transfer failed.');
        $cleanupFailure = $case === 'cleanup cancellation'
            ? new CanceledException('The upload source cleanup was canceled.')
            : new LogicException('The upload source cleanup failed.');
        $ownerId = Coroutine::create(static function () use ($case, $demanded, $outcome, $failure, $cleanupFailure, &$sourceClosed): void {
            $stream = new ChunkStream(static function (Closure $push, ?UploadReader $reader) use ($case, $demanded, $failure): void {
                $reader->read(65536);
                $demanded->push(true);

                if ($case === 'consumer cancellation') {
                    Coroutine::sleep(10);
                }

                throw $failure;
            }, upload: (static function () use ($cleanupFailure, &$sourceClosed): Generator {
                try {
                    yield str_repeat('a', 65536);
                    yield str_repeat('b', 65536);
                } finally {
                    $sourceClosed = true;

                    throw $cleanupFailure;
                }
            })());

            try {
                iterator_to_array($stream);
                $outcome->push(null);
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        });

        try {
            $this->assertTrue($demanded->pop(1));

            if ($case === 'consumer cancellation') {
                EngineCoroutine::cancelById($ownerId, throwException: true);
            }

            Coroutine::join([$ownerId], 1);
            $this->assertFalse(Coroutine::exists($ownerId));
        } finally {
            if (Coroutine::exists($ownerId)) {
                EngineCoroutine::cancelById($ownerId);
                Coroutine::join([$ownerId], 1);
            }
        }

        $caught = $outcome->pop(1);

        $this->assertTrue($sourceClosed);

        if ($case === 'consumer cancellation') {
            $this->assertInstanceOf(CanceledException::class, $caught);
            $this->assertNotSame($cleanupFailure, $caught);
        } else {
            // Only a cancellation during cleanup replaces a failure that is not itself a cancellation.
            $this->assertSame($case === 'cleanup cancellation' ? $cleanupFailure : $failure, $caught);
        }
    }

    /**
     * Provide original failures whose upload source then fails while it is cleaned up.
     */
    public static function uploadCleanupFailures(): iterable
    {
        yield 'producer failure' => ['producer failure'];
        yield 'consumer cancellation' => ['consumer cancellation'];
        yield 'cleanup cancellation' => ['cleanup cancellation'];
    }

    #[DataProvider('cancellationModes')]
    public function testCancellationDuringCloseStillJoinsDeferredCleanup(bool $throwException): void
    {
        $ready = new Channel(1);
        $releaseCleanup = new Channel(1);
        $outcome = new Channel(1);
        $producerId = null;
        $ownerId = Coroutine::create(static function () use ($ready, $releaseCleanup, $outcome, &$producerId): void {
            $stream = new ChunkStream(static function () use ($ready, $releaseCleanup, &$producerId): void {
                $producerId = Coroutine::id();
                Coroutine::defer(static function () use ($ready, $releaseCleanup): void {
                    $ready->push(true);
                    $releaseCleanup->pop();
                });
            });

            try {
                iterator_to_array($stream);
                $outcome->push(null);
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        });

        try {
            $this->assertTrue($ready->pop(1));
            EngineCoroutine::cancelById($ownerId, throwException: $throwException);

            $this->assertTrue(Coroutine::exists($ownerId));
            $this->assertTrue(Coroutine::exists($producerId));
            $this->assertFalse($outcome->pop(0.001));
        } finally {
            $releaseCleanup->push(true);
            Coroutine::join([$ownerId]);
        }

        $this->assertInstanceOf(CanceledException::class, $outcome->pop(1));
        $this->assertFalse(Coroutine::exists($producerId));
    }

    #[DataProvider('cancellationModes')]
    public function testCancelingAnOverlappingCloserStillWaitsForCleanup(bool $throwException): void
    {
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $outcomes = new Channel(2);
        $producerId = null;
        $stream = new ChunkStream(static function (Closure $push) use ($cleanupStarted, $releaseCleanup, &$producerId): void {
            $producerId = Coroutine::id();
            Coroutine::defer(static function () use ($cleanupStarted, $releaseCleanup): void {
                $cleanupStarted->push(true);
                $releaseCleanup->pop();
            });
            $push('first');
            Coroutine::sleep(10);
        });
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $close = static function () use ($stream, $outcomes): void {
            try {
                $stream->close();
                $outcomes->push(null);
            } catch (Throwable $exception) {
                $outcomes->push($exception);
            }
        };
        $closers = [Coroutine::create($close)];

        try {
            $this->assertTrue($cleanupStarted->pop(1));
            $closers[] = $waiterId = Coroutine::create($close);
            EngineCoroutine::cancelById($waiterId, throwException: $throwException);

            $this->assertTrue(Coroutine::exists($waiterId));
            $this->assertTrue(Coroutine::exists($producerId));
            $this->assertFalse($outcomes->pop(0.001));
        } finally {
            $releaseCleanup->close();
            Coroutine::join($closers);
            $stream->close();
        }

        $results = [$outcomes->pop(1), $outcomes->pop(1)];
        $this->assertContains(null, $results);
        $this->assertCount(1, array_filter($results, static fn (mixed $result): bool => $result instanceof CanceledException));
        $this->assertFalse(Coroutine::exists($producerId));
    }

    /**
     * Provide native cancellation with and without exception delivery.
     */
    public static function cancellationModes(): iterable
    {
        yield 'channel cancellation' => [false];
        yield 'exception cancellation' => [true];
    }

    public function testAbandonmentReleasesProducerCapturesWithoutCyclicCollection(): void
    {
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $stream = new ChunkStream(static function (Closure $push) use ($resource): void {
            $resource->used = true;

            while ($push('row'));
        });
        unset($resource);
        $gcEnabled = gc_enabled();
        gc_disable();

        try {
            foreach ($stream as $chunk) {
                $this->assertTrue($reference->get()->used);
                break;
            }

            $this->assertNull($reference->get());
        } finally {
            $stream->close();

            if ($gcEnabled) {
                gc_enable();
            }
        }
    }

    public function testStreamingManyChunksUsesBoundedMemory(): void
    {
        $stream = new ChunkStream(static function (Closure $push): void {
            for ($index = 0; $index < 4_096; ++$index) {
                if (! $push(str_repeat((string) ($index % 10), 65_536))) {
                    return;
                }
            }
        });
        $baseline = memory_get_usage();
        $peak = $baseline;
        $bytes = 0;

        foreach ($stream as $chunk) {
            $bytes += strlen($chunk);
            $peak = max($peak, memory_get_usage());
        }

        $this->assertSame(268_435_456, $bytes);
        $this->assertLessThan(2_097_152, $peak - $baseline);
    }
}
