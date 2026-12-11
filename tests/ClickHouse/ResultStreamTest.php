<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Generator;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\StreamContext;
use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\Extremes;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\ResultStream;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\StreamClosedException;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Throwable;
use WeakReference;

use function iterator_to_array;
use function strtoupper;

class ResultStreamTest extends TestCase
{
    public function testColumnsBecomeAvailableDuringIterationAndFinalMetadataWaitsForExhaustion(): void
    {
        $response = new Response('query-id');
        $context = new StreamContext($response);
        $columns = [new Column('id', Type::uint64())];
        $totals = (object) ['id' => '3'];
        $extremes = new Extremes((object) ['id' => '1'], (object) ['id' => '2']);
        $stream = new ResultStream($context, static function () use ($response, $columns, $totals, $extremes): Generator {
            $response->columns = $columns;

            yield (object) ['id' => '1'];
            yield (object) ['id' => '2'];

            $response->totals = $totals;
            $response->extremes = $extremes;
            $response->rowsBeforeLimitAtLeast = 5;
            $response->recordProgress((object) ['read_rows' => '5', 'read_bytes' => '40']);
            $response->completed = true;
        });
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $this->assertSame($columns, $stream->columns());
        $this->assertFalse($stream->completed());
        $this->assertSame('query-id', $stream->queryId());
        $this->assertSame('1', $iterator->current()->id);
        $iterator->next();
        $this->assertSame('2', $iterator->current()->id);
        $iterator->next();
        $this->assertTrue($stream->completed());
        $this->assertSame($totals, $stream->totals());
        $this->assertSame($extremes, $stream->extremes());
        $this->assertSame(5, $stream->rowsBeforeLimitAtLeast());
        $this->assertEquals(new Progress(readRows: 5, readBytes: 40), $stream->progress());
        $this->assertEquals(new Summary(readRows: 5, readBytes: 40), $stream->summary());
    }

    #[DataProvider('metadataAccessors')]
    public function testMetadataAccessBeforeAvailabilityThrows(string $accessor): void
    {
        $context = new StreamContext(new Response('query-id'));
        $stream = new ResultStream($context, static function () use ($context): Generator {
            $context->response->columns = [];
            $context->response->completed = true;

            yield from [];
        });

        try {
            $stream->{$accessor}();
            $this->fail('Unavailable metadata must not be presented as a completed response.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('metadata', $exception->getMessage());
        }

        $this->assertSame([], iterator_to_array($stream));
        $this->assertTrue($stream->completed());
        $this->assertEquals(match ($accessor) {
            'columns' => [],
            'progress' => new Progress,
            'summary' => new Summary,
            default => null,
        }, $stream->{$accessor}());
    }

    /**
     * Supply metadata whose availability depends on response consumption.
     */
    public static function metadataAccessors(): iterable
    {
        foreach (['columns', 'totals', 'extremes', 'progress', 'summary', 'rowsBeforeLimitAtLeast'] as $accessor) {
            yield $accessor => [$accessor];
        }
    }

    public function testMappingIsLazyPreservesKeysAndSharesTheCurrentAttemptMetadata(): void
    {
        $context = new StreamContext(new Response('initial-query-id'));
        $finalResponse = new Response('server-query-id');
        $finalResponse->columns = [new Column('id', Type::uint64())];
        $calls = 0;
        $source = new ResultStream($context, static function () use ($context, $finalResponse): Generator {
            $context->response = $finalResponse;

            yield 'first' => (object) ['id' => '1'];
            yield 'second' => (object) ['id' => '2'];

            $finalResponse->completed = true;
        });
        $mapped = $source->mapRows(static function (stdClass $row, string $key) use (&$calls): string {
            ++$calls;

            return $key . ':' . $row->id;
        })->mapRows(static fn (string $value): string => strtoupper($value));
        $this->assertSame(0, $calls);
        $this->assertSame('initial-query-id', $mapped->queryId());
        $this->assertSame(['first' => 'FIRST:1', 'second' => 'SECOND:2'], iterator_to_array($mapped));
        $this->assertSame(2, $calls);
        $this->assertTrue($mapped->completed());
        $this->assertTrue($source->completed());
        $this->assertSame('server-query-id', $mapped->queryId());
        $this->assertSame($finalResponse->columns, $mapped->columns());
        $this->assertEquals($source->summary(), $mapped->summary());
    }

    public function testClosingAnUnstartedMappedStreamClosesItsRetainedSource(): void
    {
        $context = new StreamContext(new Response('query-id'));
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $source = new ResultStream($context, static function () use ($resource): Generator {
            yield $resource;
        });
        unset($resource);
        $mapped = $source->mapRows(static fn (stdClass $row): stdClass => $row);
        $mapped->close();
        $this->assertNull($reference->get());
        $this->assertFalse($source->completed());
        $this->expectException(LogicException::class);
        $source->getIterator();
    }

    public function testAfterQueryRowsDistinguishesEmptyAndNullAndSharesRetryMetadata(): void
    {
        $context = new StreamContext(new Response('initial'));
        $response = new Response('retried');
        $response->columns = [new Column('id', Type::int64())];
        $calls = 0;
        $source = new ResultStream($context, static function () use ($context, $response): Generator {
            $context->response = $response;

            yield 'omit' => (object) ['id' => 1];
            yield 'null' => (object) ['id' => 2];
            yield 'replace' => (object) ['id' => 3];

            $response->totals = (object) ['id' => 6];
            $response->completed = true;
        });
        $stream = $source->afterQueryRows(static function (Collection $rows) use (&$calls): Collection {
            ++$calls;

            return match ($rows->first()->id) {
                1 => new Collection,
                2 => new Collection([null]),
                3 => new Collection(['first' => 'kept', 'second' => 'not yielded']),
            };
        });

        $this->assertSame(0, $calls);
        $this->assertSame('initial', $stream->queryId());
        $this->assertSame(['null' => null, 'replace' => 'kept'], iterator_to_array($stream));
        $this->assertSame(3, $calls);
        $this->assertSame('retried', $stream->queryId());
        $this->assertSame($source->columns(), $stream->columns());
        $this->assertSame($source->totals(), $stream->totals());
        $this->assertTrue($stream->completed());
        $this->assertTrue($context->closed);
    }

    #[DataProvider('afterQueryExitPaths')]
    public function testAfterQueryCleanupJoinsItsSourceExactlyOnce(string $exit): void
    {
        $context = new StreamContext(new Response('query-id'));
        $producerId = null;
        $finalizations = 0;
        $source = new ResultStream($context, static function () use ($context, &$producerId, &$finalizations): Generator {
            $context->chunks = new ChunkStream(
                static function (Closure $push) use (&$producerId): void {
                    $producerId = Coroutine::id();

                    while ($push('row'));
                },
                static function () use (&$finalizations): void {
                    ++$finalizations;
                },
            );

            foreach ($context->chunks as $chunk) {
                yield (object) ['value' => $chunk];
            }
        });
        $failure = new RuntimeException('Application callback failed.');
        $stream = $source->afterQueryRows(static fn (Collection $rows): Collection => $exit === 'callback failure'
            ? throw $failure : $rows);

        try {
            if ($exit === 'explicit close' || $exit === 'external close') {
                $iterator = $stream->getIterator();
                $iterator->rewind();
                $this->assertSame('row', $iterator->current()->value);
                $exit === 'explicit close' ? $stream->close() : $context->close();

                try {
                    $iterator->next();
                    $this->fail('A closed stream must not deliver another row.');
                } catch (StreamClosedException) {
                    $this->assertFalse($stream->completed());
                }
            } else {
                foreach ($stream as $row) {
                    $this->assertSame('row', $row->value);

                    if ($exit === 'consumer failure') {
                        throw $failure;
                    }

                    break;
                }

                $this->assertSame('early break', $exit);
            }
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        } finally {
            $stream->close();
        }

        $this->assertNotNull($producerId);
        $this->assertFalse(Coroutine::exists($producerId));
        $this->assertSame(1, $finalizations);
        $this->assertNull($context->chunks);
        $this->assertFalse($source->completed());
        $this->assertFalse($stream->completed());
    }

    /**
     * Supply abandonment and callback paths through the row wrapper.
     */
    public static function afterQueryExitPaths(): iterable
    {
        foreach (['early break', 'explicit close', 'external close', 'callback failure', 'consumer failure'] as $exit) {
            yield $exit => [$exit];
        }
    }

    public function testMappedEarlyBreakClosesItsProducerWithoutWaitingForCyclicCollection(): void
    {
        $context = new StreamContext(new Response('query-id'));
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $producerId = null;
        $source = new ResultStream($context, static function () use ($context, $resource, &$producerId): Generator {
            $resource->started = true;
            $context->chunks = new ChunkStream(static function (Closure $push) use (&$producerId): void {
                $producerId = Coroutine::id();

                while ($push('row'));
            });

            foreach ($context->chunks as $chunk) {
                yield (object) ['value' => $chunk];
            }
        });
        unset($resource);
        $mapped = $source->mapRows(static fn (stdClass $row): string => $row->value);

        foreach ($mapped as $value) {
            $this->assertSame('row', $value);

            break;
        }

        $this->assertNotNull($producerId);
        $this->assertFalse(Coroutine::exists($producerId));
        $this->assertNull($reference->get());
        $this->assertFalse($mapped->completed());
        $this->assertNull($context->chunks);
    }

    public function testClosingAMappedStreamWithItsIteratorRetainedReleasesSourceGenerators(): void
    {
        $context = new StreamContext(new Response('query-id'));
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $source = new ResultStream($context, static function () use ($resource): Generator {
            $resource->started = true;
            yield (object) ['id' => 1];
            yield (object) ['id' => 2];
        });
        unset($resource);
        $mapped = $source->mapRows(static fn (stdClass $row): int => $row->id);
        $iterator = $mapped->getIterator();
        $iterator->rewind();
        $this->assertSame(1, $iterator->current());
        $mapped->close();
        $this->assertNull($reference->get());
        $this->expectException(StreamClosedException::class);
        $iterator->next();
    }

    public function testClosingTheExecutionContextJoinsItsProducerAndStopsARetainedMappedIterator(): void
    {
        $context = new StreamContext(new Response('query-id'));
        $producerId = null;
        $finalizations = 0;
        $resource = new stdClass;
        $reference = WeakReference::create($resource);
        $source = new ResultStream($context, static function () use ($context, $resource, &$producerId, &$finalizations): Generator {
            $resource->started = true;
            $context->chunks = new ChunkStream(
                static function (Closure $push) use (&$producerId): void {
                    $producerId = Coroutine::id();

                    while ($push('row'));
                },
                static function () use (&$finalizations): void {
                    ++$finalizations;
                },
            );

            foreach ($context->chunks as $chunk) {
                yield (object) ['value' => $chunk];
            }
        });
        unset($resource);
        $mapped = $source->mapRows(static fn (stdClass $row): string => $row->value);
        $iterator = $mapped->getIterator();

        try {
            $iterator->rewind();
            $this->assertSame('row', $iterator->current());
            $context->close();
            $context->close();
            $this->assertTrue($context->closed);
            $this->assertNull($context->chunks);
            $this->assertFalse(Coroutine::exists($producerId));
            $this->assertSame(1, $finalizations);
            $this->assertNotNull($reference->get());

            try {
                $iterator->next();
                $this->fail('A retained iterator must not deliver a buffered row after context cleanup.');
            } catch (StreamClosedException) {
                $this->assertFalse($mapped->completed());
            }

            $this->assertNull($reference->get());
        } finally {
            $mapped->close();
        }
    }

    public function testMappingFailuresPropagateAndReleaseTheirSource(): void
    {
        $context = new StreamContext(new Response('query-id'));
        $cleaned = false;
        $source = new ResultStream($context, static function () use (&$cleaned): Generator {
            try {
                yield (object) ['id' => 1];
                yield (object) ['id' => 2];
            } finally {
                $cleaned = true;
            }
        });
        $failure = new RuntimeException('Model hydration failed.');
        $mapped = $source->mapRows(static fn () => throw $failure);

        try {
            iterator_to_array($mapped);
            $this->fail('A failed mapper must not complete normally.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($cleaned);
        $this->assertFalse($mapped->completed());
    }
}
