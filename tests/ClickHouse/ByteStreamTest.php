<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Client\ByteStream;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;

use function fseek;
use function ftell;
use function fwrite;
use function iterator_to_array;
use function str_repeat;

class ByteStreamTest extends TestCase
{
    public function testArraysAreValidatedAndRetainedAsSnapshots(): void
    {
        $chunks = ['first' => "a\0\xff", 'second' => 'b'];
        $stream = new ByteStream($chunks);
        $chunks['first'] = 'changed';

        $this->assertSame(["a\0\xff", 'b'], iterator_to_array($stream));
        $this->assertSame(["a\0\xff", 'b'], iterator_to_array($stream));
        $this->expectException(InvalidArgumentException::class);
        new ByteStream(['valid', 42]);
    }

    public function testGeneratorsStayLazyAndValidateEachChunk(): void
    {
        $advanced = false;
        $source = (static function () use (&$advanced): Generator {
            $advanced = true;
            yield 'valid';
            yield 42;
        })();
        $stream = new ByteStream($source);
        $this->assertFalse($advanced);
        $iterator = $stream->getIterator();
        $this->assertSame('valid', $iterator->current());
        $this->assertTrue($advanced);
        $this->expectException(InvalidArgumentException::class);
        $iterator->next();
    }

    public function testResourcesStartAtTheirCurrentPositionAndRemainOpen(): void
    {
        $resource = fopen('php://temp', 'w+b');

        try {
            fwrite($resource, 'prefix' . str_repeat('a', 65537));
            fseek($resource, 6);
            $stream = new ByteStream($resource);
            $this->assertSame(6, ftell($resource));
            $this->assertSame([str_repeat('a', 65536), 'a'], iterator_to_array($stream));
            $this->assertIsResource($resource);
            $this->assertSame([], iterator_to_array($stream));
        } finally {
            fclose($resource);
        }
    }

    public function testPlainStringsAreNotImplicitFilePathsOrChunkLists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ByteStream('/private/file.csv');
    }
}
