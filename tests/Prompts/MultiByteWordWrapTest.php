<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Support\Utils;
use Hypervel\Prompts\Themes\Default\Concerns\InteractsWithAnsi;
use Hypervel\Tests\TestCase;

use function count;
use function explode;
use function implode;
use function str_repeat;
use function strlen;
use function wordwrap;

class MultiByteWordWrapTest extends TestCase
{
    public function testWillMatchWordwrap(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all about how my life got flipped turned upside down and I'd like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $result = wordwrap($str);

        $mbResult = $instance->wordwrap($str);

        $this->assertSame($result, $mbResult);
    }

    public function testWillMatchWordwrapOnShorterStrings(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all\nabout how my life got\nflipped turned upside down and I'd like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $result = wordwrap($str);

        $mbResult = $instance->wordwrap($str);

        $this->assertSame($result, $mbResult);
    }

    public function testWillMatchWordwrapOnBlankLinesStrings(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all about how my life got flipped turned upside down and I'd\n\nlike to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $result = wordwrap($str);

        $mbResult = $instance->wordwrap($str);

        $this->assertSame($result, $mbResult);
    }

    public function testWillMatchWordwrapWithCutLongWordsEnabled(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all about how my life got flippppppppppppppppppppppppped turned upside down and I'd like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $result = wordwrap($str, 25);

        $mbResult = $instance->wordwrap($str, 25);

        $this->assertSame($result, $mbResult);
    }

    public function testWillMatchWordwrapWithRandomMultipleSpaces(): void
    {
        $instance = $this->getInstance();

        $str = "     This is a story all about how my life got flipped turned upside down and      I'd      like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $result = wordwrap($str, 25, "\n", true);

        $mbResult = $instance->wordwrap($str, 25, "\n", true);

        $this->assertSame($result, $mbResult);
    }

    public function testWillMatchWordwrapWithCutLongWordsDisabled(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all about how my life got flippppppppppppppppppppppppped turned upside down and I'd like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $result = wordwrap($str, 25, "\n", false);

        $mbResult = $instance->wordwrap($str, 25, "\n", false);

        $this->assertSame($result, $mbResult);
    }

    public function testWillWrapStringsWithMultiByteCharacters(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all about how my life got flippêd turnêd upsidê down and I'd likê to takê a minutê just sit right thêrê I'll têll you how I bêcamê thê princê of a town callêd Bêl-Air";

        $mbResult = $instance->wordwrap($str, 18, "\n", false);

        $expectedResult = <<<'RESULT'
        This is a story
        all about how my
        life got flippêd
        turnêd upsidê down
        and I'd likê to
        takê a minutê just
        sit right thêrê
        I'll têll you how
        I bêcamê thê
        princê of a town
        callêd Bêl-Air
        RESULT;

        $this->assertSame($mbResult, $expectedResult);
    }

    public function testWillWrapStringsWithEmojis(): void
    {
        $instance = $this->getInstance();

        $str = "This is a 📖 all about how my life got 🌀 turned upside ⬇️ and I'd like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $mbResult = $instance->wordwrap($str, 13, "\n", false);

        $expectedResult = <<<'RESULT'
        This is a 📖
        all about how
        my life got
        🌀 turned
        upside ⬇️ and
        I'd like to
        take a minute
        just sit
        right there
        I'll tell you
        how I became
        the prince of
        a town called
        Bel-Air
        RESULT;

        $this->assertSame($mbResult, $expectedResult);
    }

    public function testWillWrapStringsWithEmojisAndMultiByteCharacters(): void
    {
        $instance = $this->getInstance();

        $str = "This is a 📖 all about how my lifê got 🌀 turnêd upsidê ⬇️ and I'd likê to takê a minutê just sit right thêrê I'll têll you how I bêcamê thê princê of a town callêd Bêl-Air";

        $mbResult = $instance->wordwrap($str, 11, "\n", false);

        $expectedResult = <<<'RESULT'
        This is a
        📖 all
        about how
        my lifê got
        🌀 turnêd
        upsidê ⬇️
        and I'd
        likê to
        takê a
        minutê just
        sit right
        thêrê I'll
        têll you
        how I
        bêcamê thê
        princê of a
        town callêd
        Bêl-Air
        RESULT;

        $this->assertSame($mbResult, $expectedResult);
    }

    public function testWillWrapStringsWithCombinedEmojis(): void
    {
        $instance = $this->getInstance();

        $str = "This is a 📖 all about how my life got 🌀 turned upside ⬇️ and I'd like to take a minute just sit right there I'll tell you how I became the prince of a 👨‍👩‍👧‍👦 called Bel-Air";

        $mbResult = $instance->wordwrap($str, 13, "\n", false);

        $expectedResult = <<<'RESULT'
        This is a 📖
        all about how
        my life got
        🌀 turned
        upside ⬇️ and
        I'd like to
        take a minute
        just sit
        right there
        I'll tell you
        how I became
        the prince of
        a 👨‍👩‍👧‍👦
        called
        Bel-Air
        RESULT;

        $this->assertSame($mbResult, $expectedResult);
    }

    public function testWillHandleLongStringsWithCutLongWordsEnabled(): void
    {
        $instance = $this->getInstance();

        $str = "This is a story all about how my life got flipped turned upside down and I'd like to take a minute just sit right there I'll tell you how I became the prince of a town called Bel-Air";

        $mbResult = $instance->wordwrap($str, 13, "\n", false);

        $expectedResult = <<<'RESULT'
        This is a
        story all
        about how my
        life got
        flipped
        turned upside
        down and I'd
        like to take
        a minute just
        sit right
        there I'll
        tell you how
        I became the
        prince of a
        town called
        Bel-Air
        RESULT;

        $this->assertSame($mbResult, $expectedResult);
    }

    public function testCutsLongWordsAtGraphemeBoundaries(): void
    {
        $instance = $this->getInstance();

        foreach (["e\u{0301}", '👨‍👩‍👧', '👍🏽', '🇺🇸', '1️⃣', '가', 'का'] as $grapheme) {
            $this->assertSame($grapheme, $instance->wordwrap($grapheme, 1, "\n", true));
        }

        $this->assertSame("é\n€\n😀", $instance->wordwrap('é € 😀', 1, "\n", true));
    }

    public function testSplitsOversizedGraphemesLosslesslyAtTheSharedCeiling(): void
    {
        $instance = $this->getInstance();
        $grapheme = 'a' . str_repeat("\u{0301}", 3000);
        $lines = explode("\n", $instance->wordwrap($grapheme, 1, "\n", true));

        $this->assertGreaterThan(1, count($lines));
        $this->assertSame($grapheme, implode('', $lines));

        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(Utils::MAX_UNBREAKABLE_BYTES, strlen($line));
        }
    }

    public function testDoesNotEmitLeadingOrOverflowBlankLines(): void
    {
        $instance = $this->getInstance();

        $this->assertSame('abcdefgh', $instance->wordwrap('abcdefgh', 3, "\n", false));
        $this->assertSame('😀', $instance->wordwrap('😀', 1, "\n", false));
        $this->assertSame('😀', $instance->wordwrap('😀', 1, "\n", true));
        $this->assertSame("aa\naa\nbb\nbb", $instance->wordwrap('aaaa  bbbb', 2, "\n", true));
        $this->assertSame("aaaa\nbbbb", $instance->wordwrap('aaaa  bbbb', 2, "\n", false));
        $this->assertSame('abcdef', $instance->wordwrap(' abcdef', 4, "\n", false));
    }

    public function testNormalizesNonPositiveWidthsAndPreservesWhitespaceLines(): void
    {
        $instance = $this->getInstance();

        $this->assertSame("a\nb\nc", $instance->wordwrap('abc', 0, "\n", true));
        $this->assertSame("a\nb\nc", $instance->wordwrap('abc', -1, "\n", true));
        $this->assertSame("  \n  ", $instance->wordwrap('     ', 2, "\n", true));
    }

    public function testRetainsMalformedUtf8FallbackWhenCuttingLongWords(): void
    {
        $instance = $this->getInstance();

        $this->assertSame("a\n\xFF\nb", $instance->wordwrap("a\xFFb", 1, "\n", true));
    }

    protected function getInstance()
    {
        return new class {
            use InteractsWithAnsi;

            public function wordwrap(...$args)
            {
                return $this->mbWordwrap(...$args);
            }
        };
    }
}
