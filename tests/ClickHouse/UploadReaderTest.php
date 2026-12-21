<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Client\MultipartEncoder;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_fill;
use function array_filter;
use function array_map;
use function ceil;
use function count;
use function fflush;
use function fwrite;
use function get_resources;
use function gzdecode;
use function implode;
use function max;
use function memory_get_usage;
use function random_bytes;
use function range;
use function str_repeat;
use function stream_get_meta_data;
use function strlen;
use function substr;
use function tmpfile;

class UploadReaderTest extends TestCase
{
    #[DataProvider('bodySizes')]
    public function testCompressionThresholdAndVariableReadSizesPreserveEveryByte(int $size): void
    {
        $alphabet = implode('', array_map(chr(...), range(0, 255)));
        $body = substr(str_repeat($alphabet, (int) ceil($size / 256)), 0, $size);
        $chunks = (static function () use ($body): Generator {
            yield '';

            for ($offset = 0; $offset < strlen($body); $offset += 137) {
                yield substr($body, $offset, 137);
                yield '';
            }
        })();
        $reader = UploadReader::fromChunks($chunks);
        $result = '';
        $sizes = [1, 7, 16384, 3, 65536, 100000];
        $index = 0;

        while (($chunk = $reader->read($sizeRequested = $sizes[$index++ % count($sizes)])) !== '') {
            $this->assertLessThanOrEqual($sizeRequested, strlen($chunk));
            $result .= $chunk;
        }

        $this->assertSame($size >= 65536, $reader->compressed);
        $this->assertSame($body, $reader->compressed ? gzdecode($result) : $result);
        $this->assertSame('', $reader->read(65536));
    }

    /**
     * Provide empty, sub-threshold, exact-threshold, and multi-block bodies.
     */
    public static function bodySizes(): iterable
    {
        yield [0];
        yield [1];
        yield [65535];
        yield [65536];
        yield [65537];
        yield [262151];
    }

    public function testPreparationDoesNotAdvancePastItsBoundedPrefix(): void
    {
        $visited = 0;
        $closed = false;
        $reader = UploadReader::fromChunks((static function () use (&$visited, &$closed): Generator {
            try {
                for ($index = 0; $index < 100; ++$index) {
                    ++$visited;
                    yield str_repeat('a', 65536);
                }
            } finally {
                $closed = true;
            }
        })());

        $this->assertTrue($reader->compressed);
        $this->assertSame(1, $visited);
        $this->assertFalse($closed);

        $reader->close();
        $reader->close();

        $this->assertTrue($closed);
        $this->assertSame(1, $visited);
        $this->assertSame('', $reader->read(1));
    }

    public function testCompressionCanBeDisabledForLargeBodies(): void
    {
        $body = random_bytes(131073);
        $reader = UploadReader::fromChunks([$body], compress: false);
        $received = '';

        while (($chunk = $reader->read(4096)) !== '') {
            $received .= $chunk;
        }

        $this->assertFalse($reader->compressed);
        $this->assertSame($body, $received);
    }

    public function testManyTinySourceUnitsBecomeOneUncompressedRead(): void
    {
        $reader = UploadReader::fromChunks(array_fill(0, 1000, 'row'));

        $this->assertFalse($reader->compressed);
        $this->assertSame(str_repeat('row', 1000), $reader->read(65536));
        $this->assertSame('', $reader->read(65536));
    }

    public function testIncompressibleDataSpanningSeveralCompressionOutputsRemainsExact(): void
    {
        $body = random_bytes(262151);
        $reader = UploadReader::fromChunks([$body]);
        $result = '';
        $largestRead = 0;

        while (($chunk = $reader->read(113)) !== '') {
            $largestRead = max($largestRead, strlen($chunk));
            $result .= $chunk;
        }

        $this->assertLessThanOrEqual(113, $largestRead);
        $this->assertTrue($reader->compressed);
        $this->assertSame($body, gzdecode($result));
    }

    public function testSourceFailuresAfterPreparationKeepTheirIdentityAndReleaseTheSource(): void
    {
        $failure = new LogicException('Source failed.');
        $closed = false;
        $reader = UploadReader::fromChunks((static function () use ($failure, &$closed): Generator {
            try {
                yield str_repeat('a', 65536);

                throw $failure;
            } finally {
                $closed = true;
            }
        })());

        $this->assertNotSame('', $reader->read(65536));

        try {
            while ($reader->read(65536) !== '');

            $this->fail('The source failure must not appear as successful EOF.');
        } catch (LogicException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($closed);
        $this->assertSame('', $reader->read(65536));
    }

    #[DataProvider('compressionModes')]
    public function testPreparationFailuresKeepTheirIdentityAndUnwindSources(bool $compress): void
    {
        $failure = new LogicException('Prefix failed.');
        $closed = false;

        try {
            UploadReader::fromChunks((static function () use ($failure, &$closed): Generator {
                try {
                    yield 'prefix';

                    throw $failure;
                } finally {
                    $closed = true;
                }
            })(), compress: $compress);

            $this->fail('Preparing a failing source must throw.');
        } catch (LogicException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($closed);
    }

    /**
     * Preserve prefix validation with compression enabled or disabled.
     */
    public static function compressionModes(): iterable
    {
        yield 'compressed' => [true];
        yield 'uncompressed' => [false];
    }

    public function testMultipartFileOwnershipEndsWhenTheRetainedReaderCloses(): void
    {
        $file = tmpfile();
        $path = stream_get_meta_data($file)['uri'];
        $openHandles = static fn (): int => count(array_filter(get_resources('stream'), static fn ($stream): bool => (stream_get_meta_data($stream)['uri'] ?? null) === $path));

        try {
            fwrite($file, str_repeat('x', 131072));
            fflush($file);
            $table = ExternalTable::fromFile('targets', ['id' => 'String'], $path, 'RowBinary');
            $multipart = new MultipartEncoder(new Request('SELECT count() FROM targets', 'SELECT count() FROM targets'), [$table]);
            $reader = UploadReader::fromChunks($multipart);

            $this->assertTrue($reader->compressed);
            $this->assertSame(2, $openHandles());
            $reader->close();
            $this->assertSame(1, $openHandles());
            $this->assertIsResource($file);
        } finally {
            fclose($file);
        }
    }

    public function testExhaustedSourcesCloseWhileTheReaderIsRetained(): void
    {
        $closed = false;
        $reader = UploadReader::fromChunks((static function () use (&$closed): Generator {
            try {
                yield str_repeat('x', 131072);
            } finally {
                $closed = true;
            }
        })());

        while ($reader->read(65536) !== '');

        $this->assertTrue($closed);
        $this->assertSame('', $reader->read(1));
    }

    public function testLargeStreamingBodiesUseBoundedMemory(): void
    {
        $visited = 0;
        $closed = false;
        $baseline = memory_get_usage();
        $peak = $baseline;
        $reader = UploadReader::fromChunks((static function () use (&$visited, &$closed): Generator {
            try {
                for ($index = 0; $index < 4096; ++$index) {
                    ++$visited;
                    yield str_repeat('x', 65536);
                }
            } finally {
                $closed = true;
            }
        })());
        $bytes = 0;

        while (($chunk = $reader->read(65536)) !== '') {
            $bytes += strlen($chunk);
            $peak = max($peak, memory_get_usage());
        }

        $this->assertSame(4096, $visited);
        $this->assertTrue($closed);
        $this->assertGreaterThan(0, $bytes);
        $this->assertLessThan(2 * 1024 * 1024, $peak - $baseline);
    }

    public function testLargeIndividualChunksAreSlicedWithoutCopyingTheirTails(): void
    {
        $body = str_repeat('x', 16 * 1024 * 1024);
        $baseline = memory_get_usage();
        $reader = UploadReader::fromChunks([$body]);
        $peak = memory_get_usage();

        while ($reader->read(73) !== '') {
            $peak = max($peak, memory_get_usage());
        }

        $this->assertLessThan(2 * 1024 * 1024, $peak - $baseline);
    }
}
