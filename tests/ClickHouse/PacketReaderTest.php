<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\PacketReader;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use UnexpectedValueException;
use WeakReference;

use function array_column;
use function get_object_vars;
use function iterator_to_array;
use function json_encode;
use function max;
use function memory_get_usage;
use function str_repeat;
use function str_split;
use function strlen;
use function substr;

class PacketReaderTest extends TestCase
{
    #[DataProvider('chunkSizes')]
    public function testPacketsDecodeAcrossChunkBoundaries(int $chunkSize): void
    {
        $suffix = json_encode("\0\n\t\\\"é", JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $body = '{"progress":{"read_rows":"1"}}' . "\n"
            . '{"meta":[{"name":"id","type":"UInt64"},{"name":"payload","type":"String"}]}' . "\r\n"
            . '{"row":["42","binary' . "\xff" . substr($suffix, 1) . ']}' . "\n"
            . '{"row":["43","next"]}' . "\n"
            . '{"progress":{"read_rows":"2","read_bytes":"200"}}' . "\n";
        $response = new Response('query');
        $events = iterator_to_array($this->reader($response)->read(str_split($body, $chunkSize)), false);

        $this->assertCount(4, $events);
        $this->assertEquals(new Progress(readRows: 1), $events[0]);
        $this->assertSame('42', $events[1]->id);
        $this->assertSame("binary\xff\0\n\t\\\"é", $events[1]->payload);
        $this->assertSame(['id' => '43', 'payload' => 'next'], get_object_vars($events[2]));
        $this->assertEquals(new Progress(readRows: 2, readBytes: 200), $events[3]);
        $this->assertSame(['id', 'payload'], array_column($response->columns, 'name'));
        $this->assertFalse($response->completed);
    }

    /**
     * Exercise packet delimiters, JSON escapes, and multibyte text split across chunks.
     */
    public static function chunkSizes(): iterable
    {
        foreach ([1, 2, 3, 7, 16, 64, 65536] as $size) {
            yield (string) $size => [$size];
        }
    }

    public function testTotalsExtremesAndRowsReuseNativeMapMetadata(): void
    {
        $body = '{"meta":[{"name":"samples","type":"Map(String, Point)"}]}' . "\n"
            . '{"row":[[{"keys":"origin","values":[1,2]}]]}' . "\n"
            . '{"row":[[]]}' . "\n"
            . '{"totals":[[]]}' . "\n"
            . '{"max":[[{"keys":"origin","values":[3,4]}]]}' . "\n"
            . '{"min":[[]]}' . "\n"
            . '{"rows_before_limit_at_least":0}' . "\n";
        $response = new Response('query');
        $rows = iterator_to_array($this->reader($response)->read([$body]), false);
        $type = $response->columns[0]->type;

        $this->assertSame('Map(String, Point)', (string) $type);
        $this->assertSame([['origin', [1.0, 2.0]]], $rows[0]->samples->pairs());

        foreach ([$rows[0], $rows[1], $response->totals, $response->extremes->min, $response->extremes->max] as $row) {
            $this->assertSame($type, $row->samples->type);
        }

        $this->assertSame([], $response->totals->samples->pairs());
        $this->assertSame([], $response->extremes->min->samples->pairs());
        $this->assertSame([['origin', [3.0, 4.0]]], $response->extremes->max->samples->pairs());
        $this->assertSame(0, $response->rowsBeforeLimitAtLeast);
    }

    public function testNoSourceConsumptionOrMetadataParsingOccursBeforeFirstAdvance(): void
    {
        $started = false;
        $response = new Response('query');
        $chunks = (function () use (&$started): Generator {
            $started = true;

            yield '{"meta":[{"name":"id","type":"UInt64"}]}' . "\n";
            yield '{"row":["42"]}' . "\n";
        })();
        $rows = $this->reader($response)->read($chunks);

        $this->assertFalse($started);
        $this->assertNull($response->columns);

        $rows->rewind();

        $this->assertTrue($started);
        $this->assertSame('UInt64', (string) $response->columns[0]->type);
        $this->assertSame('42', $rows->current()->id);
        $this->assertFalse($response->completed);
    }

    public function testCompleteFinalPacketDoesNotRequireATrailingNewline(): void
    {
        $response = new Response('query');
        $rows = iterator_to_array($this->reader($response)->read([
            "\n \t\r\n",
            '{"meta":[{"name":"id","type":"Int64"}]}' . "\n",
            '{"row":["42"]}',
        ]), false);

        $this->assertSame(42, $rows[0]->id);
        $this->assertFalse($response->completed);
    }

    public function testAnIncompleteFinalPacketFailsAfterPreviouslyDeliveredRows(): void
    {
        $response = new Response('query');
        $rows = $this->reader($response)->read([
            '{"meta":[{"name":"id","type":"Int64"}]}' . "\n",
            '{"row":["42"]}' . "\n",
            '{"row":["43"',
        ]);
        $rows->rewind();

        $this->assertSame(42, $rows->current()->id);
        $this->assertFalse($response->completed);
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('invalid JSON packet');

        $rows->next();
    }

    public function testNullBytesOutsidePacketsAreNotTreatedAsWhitespace(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('invalid JSON packet');

        iterator_to_array($this->reader(new Response('query'))->read(["\0"]));
    }

    public function testEmptyStatementBodiesLeaveCompletionToTheTransport(): void
    {
        $response = new Response('query');

        $this->assertSame([], iterator_to_array($this->reader($response)->read(['', " \t\r\n", "\t"])));
        $this->assertNull($response->columns);
        $this->assertFalse($response->completed);
    }

    public function testLateServerExceptionsAreRetainedWithoutDiscardingPreviouslyDeliveredRows(): void
    {
        $response = new Response('query');
        $body = '{"meta":[{"name":"id","type":"UInt64"}]}' . "\n"
            . '{"row":["42"]}' . "\n"
            . '{"exception":"Code: 395. Query failed after producing a row."}' . "\n";
        $rows = iterator_to_array($this->reader($response)->read([$body]), false);

        $this->assertCount(1, $rows);
        $this->assertSame('42', $rows[0]->id);
        $this->assertSame('Code: 395. Query failed after producing a row.', $response->exception);
        $this->assertFalse($response->completed);
    }

    public function testServerExceptionContextSurvivesASubsequentProducerFailure(): void
    {
        $response = new Response('query');
        $failure = new RuntimeException('Transfer reset.');
        $chunks = (function () use ($failure): Generator {
            yield '{"exception":"Code: 159. Server timeout."}' . "\n";

            throw $failure;
        })();

        try {
            iterator_to_array($this->reader($response)->read($chunks));
            $this->fail('The source failure was not propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame('Code: 159. Server timeout.', $response->exception);
            $this->assertFalse($response->completed);
        }
    }

    #[DataProvider('invalidPackets')]
    public function testInvalidPacketStructureFailsExplicitly(string $body, string $message): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage($message);

        iterator_to_array($this->reader(new Response('query'))->read([$body]));
    }

    /**
     * Supply malformed envelopes and duplicated single-occurrence metadata.
     */
    public static function invalidPackets(): iterable
    {
        $metadata = '{"meta":[{"name":"id","type":"Int64"}]}' . "\n";

        yield 'array envelope' => ['[]', 'exactly one envelope field'];
        yield 'empty envelope' => ['{}', 'exactly one envelope field'];
        yield 'multiple fields' => ['{"meta":[],"row":[]}', 'exactly one envelope field'];
        yield 'unknown packet' => ['{"unknown":0}', 'Unknown ClickHouse response packet'];
        yield 'non-list metadata' => ['{"meta":{}}', 'metadata must be a list'];
        yield 'missing column name' => ['{"meta":[{"type":"Int64"}]}', 'declare a name and type'];
        yield 'invalid column type' => ['{"meta":[{"name":"id","type":"Array("}]}', 'invalid column type declaration'];
        yield 'duplicate names' => ['{"meta":[{"name":"id","type":"Int64"},{"name":"id","type":"String"}]}', 'Duplicate ClickHouse output column [id]. Alias duplicate columns or use a raw-format stream.'];
        yield 'duplicate numeric names' => ['{"meta":[{"name":"0","type":"Int64"},{"name":"0","type":"String"}]}', 'Duplicate ClickHouse output column [0]. Alias duplicate columns or use a raw-format stream.'];
        yield 'duplicate meta' => [$metadata . $metadata, 'duplicate column metadata'];
        yield 'duplicate empty meta' => ['{"meta":[]}' . "\n" . '{"meta":[]}', 'duplicate column metadata'];

        foreach (['row', 'totals', 'min', 'max'] as $name) {
            yield $name . ' before meta' => ['{"' . $name . '":[1]}', 'row before column metadata'];
        }

        yield 'non-list row' => [$metadata . '{"row":{"id":1}}', 'positional list'];
        yield 'short row' => [$metadata . '{"row":[]}', 'row does not match its column metadata'];
        yield 'long row' => [$metadata . '{"row":[1,2]}', 'row does not match its column metadata'];
        yield 'progress list' => ['{"progress":[]}', 'object of cumulative counters'];
        yield 'duplicate totals' => [$metadata . '{"totals":[1]}' . "\n" . '{"totals":[1]}', 'duplicate totals'];
        yield 'duplicate min' => [$metadata . '{"min":[1]}' . "\n" . '{"min":[1]}', 'duplicate minimum'];
        yield 'duplicate max' => [$metadata . '{"max":[1]}' . "\n" . '{"max":[1]}', 'duplicate maximum'];
        yield 'incomplete extremes' => [$metadata . '{"min":[1]}', 'without both extremes rows'];
        yield 'duplicate zero estimate' => ['{"rows_before_limit_at_least":0}' . "\n" . '{"rows_before_limit_at_least":0}', 'duplicate pre-limit row estimate'];
        yield 'non-message exception' => ['{"exception":{}}', 'must contain a message'];
        yield 'packet after exception' => ['{"exception":"failure"}' . "\n" . '{"row":[1]}', 'packet after its exception'];
    }

    #[DataProvider('protocolFailures')]
    public function testProtocolFailuresCaptureTheAttemptWithoutWrappingReaderChecks(string $body, ?string $previousClass): void
    {
        $response = new Response('initial-query-id');
        $request = new Request('SELECT {p0:Int64}', 'SELECT ?');
        $reader = new PacketReader($response, new BinaryJsonDecoder, new ValueDecoder, $request);
        $chunks = (static function () use ($response, $body): Generator {
            $response->endpoint = 'http://localhost:8123/';

            yield $body;
        })();
        $response->recordHeader('X-ClickHouse-Query-Id', 'server-query-id');
        $this->assertFalse(isset($response->endpoint));

        try {
            iterator_to_array($reader->read($chunks));
            $this->fail('Malformed response packets must fail with protocol context.');
        } catch (ConnectionException $exception) {
            $this->assertSame(0, $exception->getCode());
            $this->assertSame('http://localhost:8123/', $exception->endpoint);
            $this->assertSame('server-query-id', $exception->queryId);
            $this->assertSame($request, $exception->request);

            if ($previousClass === null) {
                $this->assertNull($exception->getPrevious());
            } else {
                $this->assertInstanceOf($previousClass, $exception->getPrevious());
                $this->assertNull($exception->getPrevious()->getPrevious());
            }
        }

        $this->assertFalse($response->completed);
    }

    /**
     * Distinguish the reader's own checks from failures in its generic decoders.
     */
    public static function protocolFailures(): iterable
    {
        $metadata = '{"meta":[{"name":"id","type":"Int64"}]}' . "\n";

        yield 'incomplete JSON' => ['{"row":[', JsonException::class];
        yield 'invalid type declaration' => ['{"meta":[{"name":"id","type":"Array("}]}', InvalidArgumentException::class];
        yield 'row width' => [$metadata . '{"row":[]}', UnexpectedValueException::class];
        yield 'envelope shape' => ['[]', null];
        yield 'incomplete extremes' => [$metadata . '{"min":[1]}', null];
    }

    #[DataProvider('sourceFailures')]
    public function testSourceDecoderLikeExceptionsRetainTheirIdentity(string $exceptionClass, bool $afterPacket): void
    {
        $response = new Response('query');
        $failure = new $exceptionClass('Application input failed.');
        $chunks = (static function () use ($failure, $afterPacket): Generator {
            if ($afterPacket) {
                yield '{"progress":{"read_rows":"1"}}' . "\n";
            }

            throw $failure;
        })();
        $received = [];

        try {
            foreach ($this->reader($response)->read($chunks) as $packet) {
                $received[] = $packet;
            }

            $this->fail('The original source failure must propagate.');
        } catch (JsonException|UnexpectedValueException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertCount($afterPacket ? 1 : 0, $received);
        $this->assertFalse($response->completed);
    }

    /**
     * Supply application failures whose PHP classes also occur during decoding.
     */
    public static function sourceFailures(): iterable
    {
        foreach ([JsonException::class, UnexpectedValueException::class] as $class) {
            yield $class . ' before output' => [$class, false];
            yield $class . ' after output' => [$class, true];
        }
    }

    public function testUnknownPacketDiagnosticsDoNotIncludeTheResponseFieldOrValue(): void
    {
        $body = json_encode([str_repeat('private-field', 1000) => 'private-value'], JSON_THROW_ON_ERROR);

        try {
            iterator_to_array($this->reader(new Response('query'))->read([$body]));
            $this->fail('Unknown packets must be rejected.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Unknown ClickHouse response packet.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function testLargePacketsSpanSmallChunksWithoutLosingBytes(): void
    {
        $value = str_repeat('payload', 20000);
        $body = '{"meta":[{"name":"payload","type":"String"}]}' . "\n" . '{"row":["' . $value . '"]}' . "\n";
        $chunks = (function () use ($body): Generator {
            for ($offset = 0; $offset < strlen($body); $offset += 17) {
                yield substr($body, $offset, 17);
            }
        })();
        $rows = iterator_to_array($this->reader(new Response('query'))->read($chunks), false);

        $this->assertCount(1, $rows);
        $this->assertSame($value, $rows[0]->payload);
    }

    public function testStreamingDoesNotRetainPreviouslyConsumedRows(): void
    {
        $response = new Response('query');
        $chunks = (function (): Generator {
            yield '{"meta":[{"name":"payload","type":"String"}]}' . "\n";

            $packet = '{"row":["' . str_repeat('x', 1024) . '"]}' . "\n";

            for ($index = 0; $index < 25000; ++$index) {
                yield $packet;
            }
        })();
        $baseline = memory_get_usage(true);
        $maximum = $baseline;
        $first = null;
        $count = 0;

        foreach ($this->reader($response)->read($chunks) as $row) {
            $first ??= WeakReference::create($row);
            ++$count;
            $maximum = max($maximum, memory_get_usage(true));

            if ($count === 2) {
                $this->assertNull($first->get());
            }
        }

        $this->assertSame(25000, $count);
        $this->assertLessThan(4 * 1024 * 1024, $maximum - $baseline);
        $this->assertFalse($response->completed);
    }

    /**
     * Create a reader with the same stateless codecs used by buffered and streamed queries.
     */
    protected function reader(Response $response, ?Request $request = null): PacketReader
    {
        $response->endpoint = 'http://localhost:8123/';

        return new PacketReader($response, new BinaryJsonDecoder, new ValueDecoder, $request ?? new Request('SELECT 1', 'SELECT 1'));
    }
}
