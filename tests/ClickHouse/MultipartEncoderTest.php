<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Client\MultipartEncoder;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;

use function implode;
use function iterator_to_array;
use function max;
use function memory_get_usage;
use function str_repeat;
use function strlen;
use function strpos;

class MultipartEncoderTest extends TestCase
{
    public function testQueryAndParameterBytesHaveExactMultipartFraming(): void
    {
        $sql = 'SELECT {p0:String}';
        $value = "\xff\0\r\n\"\\";
        $encoder = new MultipartEncoder(new Request($sql, $sql, ['p0' => $value]));
        $boundary = $encoder->boundary;
        $expected = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"query\"\r\n\r\n" . $sql . "\r\n"
            . '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"param_p0\"\r\n\r\n" . $value . "\r\n"
            . '--' . $boundary . "--\r\n";

        $this->assertSame('multipart/form-data; boundary=' . $boundary, $encoder->getContentType());
        $this->assertSame($expected, implode('', iterator_to_array($encoder)));
        $this->assertTrue($encoder->replayable);
        $this->assertFalse($encoder->mapsAsPairs);
    }

    public function testEveryTableMetadataFieldPrecedesTheFirstFile(): void
    {
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [
            ExternalTable::fromStream('first', ['id' => 'UInt64'], ["1\n"], 'CSV'),
            ExternalTable::fromRows('second', ['id' => 'UInt64'], [['id' => 2]]),
        ]);
        $body = implode('', iterator_to_array($encoder));
        $firstFile = strpos($body, 'filename="data"');

        foreach (['first_format', 'first_structure', 'second_format', 'second_structure'] as $field) {
            $this->assertLessThan($firstFile, strpos($body, 'name="' . $field . '"'));
        }

        $this->assertStringContainsString("name=\"first_format\"\r\n\r\nCSV\r\n", $body);
        $this->assertStringContainsString("name=\"second_structure\"\r\n\r\nid UInt64\r\n", $body);
        $this->assertStringContainsString("name=\"first\"; filename=\"data\"\r\nContent-Type: application/octet-stream\r\n\r\n1\n\r\n", $body);
        $this->assertStringContainsString("{\"id\":2}\n\r\n", $body);
        $this->assertStringNotContainsString('name="input_format_', $body);
    }

    public function testHeadersEscapeNamesWithoutChangingTheData(): void
    {
        $name = 'tenant "events"\日';
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [ExternalTable::fromStream($name, ['id' => 'String'], ['bytes'], 'CSV')]);
        $body = implode('', iterator_to_array($encoder));

        $this->assertStringContainsString('name="tenant \"events\"\\\日_format"', $body);
        $this->assertStringContainsString('name="tenant \"events\"\\\日"; filename="data"', $body);
        $this->assertStringContainsString("\r\n\r\nbytes\r\n", $body);
    }

    public function testActualMetadataCollisionsRejectBeforeInvokingFactories(): void
    {
        $sql = 'SELECT {targets_structure:String}';
        $table = ExternalTable::fromRows('param_targets', ['id' => 'UInt64'], static fn () => throw new LogicException('Must not prepare the source.'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('conflicts');

        new MultipartEncoder(new Request($sql, $sql, ['targets_structure' => 'binding']), [$table]);
    }

    public function testDuplicateTablesRejectBeforeInvokingFactories(): void
    {
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], static fn () => throw new LogicException('Must not prepare the source.'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unique');

        new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [$table, $table]);
    }

    public function testNamesDoNotRejectWholeParameterPrefixesOrQueryFileParts(): void
    {
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [
            ExternalTable::fromRows('query', ['id' => 'UInt64'], [['id' => 1]]),
            ExternalTable::fromRows('param_targets', ['id' => 'UInt64'], [['id' => 2]]),
        ]);
        $body = implode('', iterator_to_array($encoder));

        $this->assertStringContainsString('name="query"; filename="data"', $body);
        $this->assertStringContainsString('name="param_targets"; filename="data"', $body);
    }

    public function testSharedMapModeIncludesRequirementsDiscoveredByRowFactories(): void
    {
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [
            ExternalTable::fromRows('first', ['map' => 'Map(String, UInt8)'], [['map' => MapValue::fromArray(['key' => 1])]]),
            ExternalTable::fromRows('second', ['map' => 'Map(Bool, UInt8)'], static fn (): array => [['map' => MapValue::fromPairs([[true, 2]])]]),
        ]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertTrue($encoder->replayable);
        $body = implode('', iterator_to_array($encoder));
        $this->assertStringContainsString("{\"map\":[{\"keys\":\"key\",\"values\":1}]}\n", $body);
        $this->assertStringContainsString("{\"map\":[{\"keys\":true,\"values\":2}]}\n", $body);
    }

    public function testAnotherSourcesModeAllowsStreamingCompositeMapsWithoutRewritingRawBytes(): void
    {
        $rows = (static function (): Generator {
            yield ['map' => MapValue::fromPairs([[[1, 2], 'value']])];
        })();
        $raw = '{"map":[{"keys":"key","values":1}]}';
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [
            ExternalTable::fromRows('first', ['map' => 'Map(Tuple(UInt8, UInt8), String)'], $rows),
            ExternalTable::fromStream('second', ['map' => 'Map(String, UInt8)'], [$raw], 'JSONEachRow', mapsAsPairs: true),
        ]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertFalse($encoder->replayable);
        $body = implode('', iterator_to_array($encoder));
        $this->assertStringContainsString("{\"map\":[{\"keys\":[1,2],\"values\":\"value\"}]}\n", $body);
        $this->assertStringContainsString("\r\n\r\n" . $raw . "\r\n", $body);
    }

    public function testByteSourcesAreNotAdvancedWhilePreparingMetadata(): void
    {
        $visited = false;
        $source = (static function () use (&$visited): Generator {
            $visited = true;
            yield 'bytes';
        })();
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [ExternalTable::fromStream('targets', ['id' => 'String'], $source, 'CSV')]);
        $iterator = $encoder->getIterator();

        $this->assertFalse($visited);
        $this->assertStringContainsString('name="query"', $iterator->current());
        $this->assertFalse($visited);
    }

    public function testLargeSourcesRemainBoundedAndSourceCleanupSurvivesRetainedEncoder(): void
    {
        $finished = false;
        $table = ExternalTable::fromStream('targets', ['value' => 'String'], static function () use (&$finished): Generator {
            try {
                for ($index = 0; $index < 4096; ++$index) {
                    yield str_repeat('x', 65536);
                }
            } finally {
                $finished = true;
            }
        }, 'RowBinary');
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [$table]);
        $baseline = memory_get_usage();
        $peak = $baseline;
        $bytes = 0;

        foreach ($encoder as $chunk) {
            $bytes += strlen($chunk);
            $peak = max($peak, memory_get_usage());
        }

        $this->assertGreaterThan(268435456, $bytes);
        $this->assertLessThan(2097152, $peak - $baseline);
        $this->assertTrue($finished);

        $finished = false;
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'), [$table]);
        foreach ($encoder as $chunk) {
            if (strlen($chunk) === 65536) {
                break;
            }
        }

        $this->assertTrue($finished);
        $this->assertTrue($encoder->replayable);
    }

    public function testMultipartAttemptsAreSingleUse(): void
    {
        $encoder = new MultipartEncoder(new Request('SELECT 1', 'SELECT 1'));
        iterator_to_array($encoder);
        $this->expectException(LogicException::class);

        $encoder->getIterator();
    }

    public function testEachAttemptGeneratesAFreshBoundary(): void
    {
        $request = new Request('SELECT 1', 'SELECT 1');
        $first = new MultipartEncoder($request);
        $second = new MultipartEncoder($request);

        $this->assertNotSame($first->boundary, $second->boundary);
        $this->assertLessThanOrEqual(70, strlen($first->boundary));
        $this->assertMatchesRegularExpression('/\A[-a-f0-9]+\z/', $first->boundary);
    }
}
