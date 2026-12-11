<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Generator;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\StreamContext;
use Hypervel\ClickHouse\Query\RawStream;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\QueryFailed;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\QueryException;
use Hypervel\Database\StreamClosedException;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use LogicException;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function iterator_to_array;

class RawStreamTest extends TestCase
{
    public function testBinaryStreamingIsLazyAndLogsOnlyAfterExhaustion(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $started = false;
        [$stream, $connection] = $this->stream($context, static function () use ($context, &$started): Generator {
            $started = true;

            yield "\0\xff";
            yield 'last';

            $context->response->completed = true;
        });
        $events = [];
        $connection->getEventDispatcher()->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$events): void {
            $events[] = $event;
        });
        $iterator = $stream->getIterator();
        $this->assertFalse($started);
        $this->assertFalse($stream->completed());
        $this->assertSame('raw-query', $stream->queryId());
        $iterator->rewind();
        $this->assertTrue($started);
        $this->assertSame("\0\xff", $iterator->current());
        $this->assertSame([], $events);
        $this->assertSame([], $connection->getQueryLog());
        $iterator->next();
        $this->assertSame('last', $iterator->current());
        $this->assertFalse($stream->completed());
        $iterator->next();
        $this->assertFalse($iterator->valid());
        $this->assertTrue($stream->completed());
        $this->assertCount(1, $events);
        $this->assertCount(1, $connection->getQueryLog());
    }

    public function testEarlyBreakReleasesTheInnerGeneratorWithoutCyclicCollection(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $cleaned = false;
        [$stream, $connection] = $this->stream($context, static function () use ($resource, &$cleaned): Generator {
            $resource->started = true;

            try {
                yield 'first';
                yield 'last';
            } finally {
                $cleaned = true;
            }
        });
        unset($resource);
        $this->assertNotNull($reference->get());

        foreach ($stream as $chunk) {
            $this->assertSame('first', $chunk);

            break;
        }

        $this->assertTrue($cleaned);
        $this->assertNull($reference->get());
        $this->assertFalse($stream->completed());
        $this->assertSame([], $connection->getQueryLog());
    }

    public function testExplicitCloseReleasesInnerGeneratorsEvenWhenTheConsumerIteratorIsRetained(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $cleaned = false;
        [$stream, $connection] = $this->stream($context, static function () use ($resource, &$cleaned): Generator {
            $resource->started = true;

            try {
                yield 'first';
                yield 'last';
            } finally {
                $cleaned = true;
            }
        });
        unset($resource);
        $this->assertNotNull($reference->get());
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $this->assertNotNull($reference->get());
        $stream->close();
        $stream->close();
        $this->assertTrue($cleaned);
        $this->assertNull($reference->get());
        $this->assertSame([], $connection->getQueryLog());
        $this->assertSame(0, $connection->getErrorCount());
        $this->expectException(StreamClosedException::class);
        $iterator->next();
    }

    public function testUnstartedCloseReleasesTheFactoryAndAdvancingTheAcquiredIteratorThrows(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        [$stream, $connection] = $this->stream($context, static function () use ($resource): Generator {
            $resource->started = true;

            throw new RuntimeException('Unstarted execution must remain lazy.');
            yield;
        });
        unset($resource);
        $this->assertNotNull($reference->get());
        $iterator = $stream->getIterator();
        $stream->close();
        $this->assertNull($reference->get());
        $this->assertSame([], $connection->getQueryLog());
        $this->expectException(StreamClosedException::class);
        $iterator->rewind();
    }

    public function testASecondIteratorCannotBeAcquired(): void
    {
        $stream = new RawStream(new StreamContext(new Response('raw-query')), static function (): Generator {
            yield 'first';
        });
        $iterator = $stream->getIterator();
        $this->expectException(LogicException::class);
        $stream->getIterator();
    }

    public function testConsumerExceptionsRemainUnchangedAndCloseTheProducer(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $producerId = null;
        [$stream, $connection] = $this->stream($context, static function () use ($context, &$producerId): Generator {
            $context->chunks = new ChunkStream(static function (Closure $push) use (&$producerId): void {
                $producerId = Coroutine::id();

                while ($push('bytes'));
            });

            yield from $context->chunks;
        });
        $failure = new RuntimeException('The destination failed.');

        try {
            foreach ($stream as $chunk) {
                throw $failure;
            }
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNotNull($producerId);
        $this->assertFalse(Coroutine::exists($producerId));
        $this->assertNull($context->chunks);
        $this->assertSame([], $connection->getQueryLog());
    }

    public function testAProducerFailureAfterOutputUsesTheFrameworkFailureBoundary(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $failure = new RuntimeException('The source failed.');
        [$stream, $connection] = $this->stream($context, static function () use ($failure): Generator {
            yield 'first';

            throw $failure;
        });
        $events = [];
        $connection->getEventDispatcher()->listen(QueryFailed::class, static function (QueryFailed $event) use (&$events): void {
            $events[] = $event;
        });
        $chunks = [];

        try {
            foreach ($stream as $chunk) {
                $chunks[] = $chunk;
            }

            $this->fail('A failed response must not complete successfully.');
        } catch (QueryException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertSame(['first'], $chunks);
        $this->assertFalse($stream->completed());
        $this->assertSame([], $connection->getQueryLog());
        $this->assertCount(1, $events);
        $this->assertSame(1, $connection->getErrorCount());
    }

    public function testCancellationPassesThroughWithoutQueryFailureAccounting(): void
    {
        $context = new StreamContext(new Response('raw-query'));
        $cancellation = new CanceledException('The request was canceled.');
        [$stream, $connection] = $this->stream($context, static function () use ($cancellation): Generator {
            yield 'first';

            throw $cancellation;
        });

        try {
            iterator_to_array($stream);
            $this->fail('Cancellation must propagate.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertFalse($stream->completed());
        $this->assertSame([], $connection->getQueryLog());
        $this->assertSame(0, $connection->getErrorCount());
    }

    /**
     * Exercise the actual framework execution boundary without opening a database.
     *
     * @param Closure(): Generator<int, string> $source
     * @return array{RawStream, PdoConnection}
     */
    protected function stream(StreamContext $context, Closure $source): array
    {
        $connection = new PdoConnection(static fn () => throw new LogicException('This test must not open PDO.'), config: ['name' => 'analytics']);
        $connection->setEventDispatcher(new Dispatcher);
        $connection->enableQueryLog();
        $method = new ReflectionMethod(Connection::class, 'runStreaming');

        return [new RawStream($context, static fn (): Generator => $method->invoke($connection, 'SELECT 1', [], $source)), $connection];
    }
}
