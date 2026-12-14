<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Position;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;
use function strlen;

class LineCounterTest extends TestCase
{
    public function testFindsLinesAndBothColumnFormatsAtByteOffsets(): void
    {
        $source = "a\r\nb\rc\n\u{00e9}\u{1f680}x";
        $counter = new LineCounter;

        foreach ([3, 5, 7] as $offset) {
            $counter->addNewLine($offset);
        }

        $this->assertEquals(new Position(1, 1, 1), $counter->positionAt($source, 0));
        $this->assertEquals(new Position(1, 3, 3), $counter->positionAt($source, 2));
        $this->assertEquals(new Position(2, 1, 1), $counter->positionAt($source, 3));
        $this->assertEquals(new Position(3, 1, 1), $counter->positionAt($source, 5));
        $this->assertEquals(new Position(4, 2, 2), $counter->positionAt($source, 9));
        $this->assertEquals(new Position(4, 3, 4), $counter->positionAt($source, 13));
        $this->assertEquals(new Position(4, 4, 5), $counter->positionAt($source, strlen($source)));
        $this->assertEquals(new Position(1, 1, 1), (new LineCounter)->positionAt('', 0));
    }

    public function testLongLineColumnsWorkBackwardsAndWithAReplacementSource(): void
    {
        $counter = new LineCounter;
        $source = str_repeat('a', 1023) . "\u{1f680}" . str_repeat('é', 1024);
        $this->assertEquals(new Position(1, 2049, 2050), $counter->positionAt($source, strlen($source)));
        $this->assertEquals(new Position(1, 1025, 1026), $counter->positionAt($source, 1027));

        $ascii = str_repeat('a', strlen($source));
        $this->assertEquals(new Position(1, 1028, 1028), $counter->positionAt($ascii, 1027));
    }

    #[DataProvider('invalidOffsets')]
    public function testRejectsOffsetsOutsideTheSourceOrInsideACharacter(int $offset): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new LineCounter)->positionAt("\u{1f680}", $offset);
    }

    /**
     * Provide offsets outside the source or inside a UTF-8 character.
     */
    public static function invalidOffsets(): iterable
    {
        yield 'negative' => [-1];
        yield 'past end' => [5];
        yield 'continuation byte' => [2];
    }
}
