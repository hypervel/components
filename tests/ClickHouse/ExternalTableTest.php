<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Client\JsonEachRowEncoder;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function count;
use function fflush;
use function fseek;
use function ftell;
use function fwrite;
use function get_resources;
use function iterator_to_array;
use function str_repeat;
use function stream_get_meta_data;
use function tmpfile;

class ExternalTableTest extends TestCase
{
    public function testRowsRetainTypedStructureAndUseItsColumnOrder(): void
    {
        $type = Type::uint64();
        $table = ExternalTable::fromRows('targets', ['id' => $type, 'label' => 'String'], [['label' => 'first', 'id' => 42]]);

        $this->assertSame('targets', $table->name);
        $this->assertSame('JSONEachRow', $table->format);
        $this->assertSame($type, $table->structure['id']);
        $this->assertSame('String', (string) $table->structure['label']);
        $this->assertSame('id UInt64, label String', $table->getStructure());
        $this->assertSame(["{\"id\":42,\"label\":\"first\"}\n"], iterator_to_array($table->prepare()));
        $this->assertTrue($table->replayable);
        $this->assertFalse($table->mapsAsPairs);
    }

    public function testStructureQuotesNonordinaryColumnNames(): void
    {
        $table = ExternalTable::fromRows('targets', [
            'tenant id' => 'UInt64',
            'a`b\c' => 'Array(String)',
            0 => Type::nullable(Type::string()),
            "line\nname" => 'String',
        ], []);

        $this->assertSame('`tenant id` UInt64, `a\`b\\\c` Array(String), `0` Nullable(String), `line\nname` String', $table->getStructure());
    }

    #[DataProvider('tableNames')]
    public function testNamesRetainNativeIdentifierBytes(string $name): void
    {
        $this->assertSame($name, ExternalTable::fromRows($name, ['id' => 'UInt64'], [])->name);
    }

    /**
     * Provide native identifier spellings accepted in multipart headers.
     */
    public static function tableNames(): iterable
    {
        yield ['targets'];
        yield ['tenant targets'];
        yield ['événements'];
        yield ['a"b'];
        yield ['a\b'];
        yield ['tenant.events'];
        yield ['a`b'];
        yield ['0'];
    }

    #[DataProvider('invalidDescriptions')]
    public function testInvalidDescriptionsRejectBeforeReadingSources(string $name, array $structure, string $format): void
    {
        $this->expectException(InvalidArgumentException::class);

        ExternalTable::fromStream($name, $structure, static fn () => throw new LogicException('Must not consume the source.'), $format);
    }

    /**
     * Provide descriptions that cannot form a valid upload.
     */
    public static function invalidDescriptions(): iterable
    {
        yield ['', ['id' => 'UInt64'], 'CSV'];
        yield ["header\r\nname", ['id' => 'UInt64'], 'CSV'];
        yield ["nul\0name", ['id' => 'UInt64'], 'CSV'];
        yield ["del\x7f", ['id' => 'UInt64'], 'CSV'];
        yield ['targets', [], 'CSV'];
        yield ['targets', ['' => 'UInt64'], 'CSV'];
        yield ['targets', ['id' => 1], 'CSV'];
        yield ['targets', ['id' => 'Array('], 'CSV'];
        yield ['targets', ['id' => 'UInt64'], ''];
        yield ['targets', ['id' => 'UInt64'], 'CSV SETTINGS x=1'];
        yield ['targets', ['id' => 'UInt64'], "CSV\r\n"];
        yield ['targets', ['id' => 'UInt64'], '1Invalid'];
        yield ['targets', ['id' => 'UInt64'], '_Invalid'];
    }

    public function testFutureFormatNamesAllowUnderscoresWithoutConsumingTheSource(): void
    {
        $table = ExternalTable::fromStream('targets', ['id' => 'UInt64'], static fn () => throw new LogicException('Must not consume the source.'), 'Future_Format2');

        $this->assertSame('Future_Format2', $table->format);
    }

    public function testArrayRowsAreSnapshottedAndNormalizedOnlyOnce(): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;

            public int $value = 1;

            /**
             * Count conversions while exposing the current value.
             */
            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return $this->value;
            }
        };
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], [['id' => $value]]);
        $value->value = 2;
        $first = $table->prepare();

        $this->assertSame($first, $table->prepare());
        $this->assertSame(["{\"id\":1}\n"], iterator_to_array($first));
        $this->assertSame(["{\"id\":1}\n"], iterator_to_array($table->prepare()));
        $this->assertSame(1, $value->calls);
    }

    public function testRowFactoriesPrepareANewEncoderForEachAttempt(): void
    {
        $calls = 0;
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], static function () use (&$calls): array {
            ++$calls;

            return [['id' => 42]];
        });

        $this->assertSame(0, $calls);
        $first = $table->prepare();
        $second = $table->prepare();
        $this->assertNotSame($first, $second);
        $this->assertSame(2, $calls);
        $this->assertSame(iterator_to_array($first), iterator_to_array($second));
        $this->assertTrue($table->replayable);
    }

    public function testDirectRowIteratorsAreLazyAndNotReplayable(): void
    {
        $visited = false;
        $rows = (static function () use (&$visited): Generator {
            $visited = true;
            yield ['id' => 42];
        })();
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], $rows);
        $prepared = $table->prepare();

        $this->assertFalse($visited);
        $this->assertFalse($table->replayable);
        $this->assertSame(["{\"id\":42}\n"], iterator_to_array($prepared));
        $this->assertTrue($visited);
    }

    public function testRowEncodersExposeTheirRequirementsForOneSharedRequestMode(): void
    {
        $first = ExternalTable::fromRows('first', ['map' => 'Map(String, UInt8)'], [['map' => MapValue::fromArray(['key' => 1])]]);
        $second = ExternalTable::fromRows('second', ['map' => 'Map(Bool, UInt8)'], [['map' => MapValue::fromPairs([[true, 2]])]]);
        $firstRows = $first->prepare();
        $secondRows = $second->prepare();

        $this->assertFalse($first->mapsAsPairs);
        $this->assertTrue($second->mapsAsPairs);
        $this->assertInstanceOf(JsonEachRowEncoder::class, $firstRows);
        $this->assertInstanceOf(JsonEachRowEncoder::class, $secondRows);
        $mode = $firstRows->mapsAsPairs || $secondRows->mapsAsPairs;
        $this->assertSame(["{\"map\":[{\"keys\":\"key\",\"values\":1}]}\n"], iterator_to_array($firstRows->encodeRows($mode)));
        $this->assertSame(["{\"map\":[{\"keys\":true,\"values\":2}]}\n"], iterator_to_array($secondRows->encodeRows($mode)));
    }

    #[DataProvider('singleUseIterators')]
    public function testDirectIteratorsAreClaimedAtPreparation(bool $rows, bool $consume): void
    {
        $visited = false;
        $source = (static function () use (&$visited, $rows): Generator {
            $visited = true;
            yield $rows ? ['id' => 42] : "42\n";
        })();
        $table = $rows
            ? ExternalTable::fromRows('targets', ['id' => 'UInt64'], $source)
            : ExternalTable::fromStream('targets', ['id' => 'UInt64'], $source, 'CSV');
        $prepared = $table->prepare();

        $this->assertFalse($visited);

        if ($consume) {
            $this->assertSame($rows ? ["{\"id\":42}\n"] : ["42\n"], iterator_to_array($prepared));
        }

        unset($prepared);
        $this->assertSame($consume, $visited);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Use an array, closure factory, or file for repeated queries.');

        $table->prepare();
    }

    /**
     * Cover consumed and abandoned preparations for both iterator formats.
     */
    public static function singleUseIterators(): iterable
    {
        yield 'abandoned rows' => [true, false];
        yield 'consumed rows' => [true, true];
        yield 'abandoned bytes' => [false, false];
        yield 'consumed bytes' => [false, true];
    }

    public function testRawArraysRetainBinaryBytesAndCanReplay(): void
    {
        $chunks = ["\0\xff", '', "\r\n"];
        $table = ExternalTable::fromStream('targets', ['id' => 'String'], $chunks, 'RowBinary', mapsAsPairs: true);
        $chunks[0] = 'changed';

        $this->assertSame(["\0\xff", '', "\r\n"], iterator_to_array($table->prepare()));
        $this->assertSame($table->prepare(), $table->prepare());
        $this->assertSame('RowBinary', $table->format);
        $this->assertTrue($table->replayable);
        $this->assertTrue($table->mapsAsPairs);
    }

    public function testRawByteFactoriesReturnFreshStreamsWithoutBeingReinterpretedAsRows(): void
    {
        $calls = 0;
        $table = ExternalTable::fromStream('targets', ['id' => 'UInt64'], static function () use (&$calls): JsonEachRowEncoder {
            ++$calls;

            return new JsonEachRowEncoder([['id' => 42]]);
        }, 'JSONEachRow');

        $this->assertSame(0, $calls);
        $first = $table->prepare();
        $this->assertNotInstanceOf(JsonEachRowEncoder::class, $first);
        $this->assertSame(["{\"id\":42}\n"], iterator_to_array($first));
        $this->assertSame(["{\"id\":42}\n"], iterator_to_array($table->prepare()));
        $this->assertSame(2, $calls);
        $this->assertTrue($table->replayable);
    }

    public function testRawIteratorValidationIsIncrementalAndKeepsTheValidPrefix(): void
    {
        $chunks = (static function (): Generator {
            yield 'valid';
            yield 42;
        })();
        $table = ExternalTable::fromStream('targets', ['id' => 'String'], $chunks, 'CSV');
        $iterator = (static function () use ($table): Generator {
            yield from $table->prepare();
        })();

        $this->assertFalse($table->replayable);
        $this->assertSame('valid', $iterator->current());
        $this->expectException(InvalidArgumentException::class);
        $iterator->next();
    }

    public function testRawArraysAreValidatedBeforeUpload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ExternalTable::fromStream('targets', ['id' => 'String'], ['valid', 42], 'CSV');
    }

    public function testArraysReturnedByRawFactoriesAreAlsoValidated(): void
    {
        $table = ExternalTable::fromStream('targets', ['id' => 'String'], static fn (): array => [42], 'CSV');
        $this->expectException(InvalidArgumentException::class);

        iterator_to_array($table->prepare());
    }

    public function testCallerOwnedResourcesStayOpenAndStartAtTheirCurrentPosition(): void
    {
        $resource = fopen('php://memory', 'w+b');

        try {
            fwrite($resource, "skip\0\xff\n");
            fseek($resource, 4);
            $table = ExternalTable::fromStream('targets', ['id' => 'String'], $resource, 'RowBinary');

            $this->assertFalse($table->replayable);
            $prepared = $table->prepare();
            $this->assertSame(4, ftell($resource));
            $this->assertSame(["\0\xff\n"], iterator_to_array($prepared));
            $this->assertIsResource($resource);

            try {
                $table->prepare();
                $this->fail('A caller-owned resource must not silently produce an empty second upload.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('already been prepared', $exception->getMessage());
                $this->assertIsResource($resource);
            }
        } finally {
            fclose($resource);
        }
    }

    public function testFileHandlesOpenLazilyAndCloseOnAbandonmentAndExhaustion(): void
    {
        $file = tmpfile();
        $path = stream_get_meta_data($file)['uri'];
        $openHandles = static fn (): int => count(array_filter(get_resources('stream'), static fn ($stream): bool => (stream_get_meta_data($stream)['uri'] ?? null) === $path));

        try {
            fwrite($file, str_repeat('x', 65536) . 'tail');
            fflush($file);
            $table = ExternalTable::fromFile('targets', ['id' => 'String'], $path, 'RowBinary', mapsAsPairs: true);
            $iterator = $table->prepare();

            $this->assertTrue($table->replayable);
            $this->assertTrue($table->mapsAsPairs);
            $this->assertSame(1, $openHandles());
            $this->assertSame(str_repeat('x', 65536), $iterator->current());
            $this->assertSame(2, $openHandles());
            unset($iterator);
            $this->assertSame(1, $openHandles());
            $this->assertSame([str_repeat('x', 65536), 'tail'], iterator_to_array($table->prepare()));
            $this->assertSame(1, $openHandles());
        } finally {
            fclose($file);
        }
    }

    #[DataProvider('invalidFilePaths')]
    public function testInvalidFilePathsAreRejected(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        ExternalTable::fromFile('targets', ['id' => 'String'], $path, 'CSV');
    }

    /**
     * Provide paths that cannot identify a file.
     */
    public static function invalidFilePaths(): iterable
    {
        yield [''];
        yield ["invalid\0path"];
    }
}
