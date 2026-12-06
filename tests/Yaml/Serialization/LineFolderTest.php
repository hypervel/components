<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\FoldMode;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Serialization\LineFolder;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function explode;
use function mb_strlen;
use function str_repeat;

class LineFolderTest extends TestCase
{
    #[DataProvider('foldedLines')]
    public function testFoldsAtSafeBoundaries(string $text, string $indent, FoldMode $mode, int $width, int $minimum, int $start, string $expected): void
    {
        $folds = 0;
        $result = LineFolder::fold($text, $indent, $mode, new DumpOptions(lineWidth: $width, minContentWidth: $minimum), $start, function () use (&$folds): void {
            ++$folds;
        });

        $this->assertSame($expected, $result);
        $this->assertSame($expected === $text ? 0 : 1, $folds);
    }

    /**
     * Cover upstream folding boundaries and reported escape regressions.
     */
    public static function foldedLines(): iterable
    {
        $plain = "abc def ghi jkl mno pqr stu vwx yz\n";
        $quoted = "\"abc def ghi jkl mnopqrstuvwxyz\n\"";

        yield 'disabled' => [$plain, '', FoldMode::Flow, 0, 0, 0, $plain];
        yield 'fits' => [$plain, '', FoldMode::Flow, 40, 0, 0, $plain];
        yield 'plain wide' => [$plain, '', FoldMode::Flow, 20, 0, 0, "abc def ghi jkl mno\npqr stu vwx yz\n"];
        yield 'plain multiple' => [$plain, '', FoldMode::Flow, 10, 0, 0, "abc def\nghi jkl\nmno pqr\nstu vwx yz\n"];
        yield 'indented' => [$plain, '  ', FoldMode::Flow, 10, 0, 0, "abc def\n  ghi jkl\n  mno pqr\n  stu vwx\n  yz\n"];
        yield 'indent beyond width' => [$plain, '        ', FoldMode::Flow, 7, 0, 0, "abc def\n        ghi\n        jkl\n        mno\n        pqr\n        stu\n        vwx\n        yz\n"];
        yield 'minimum content' => [$plain, '        ', FoldMode::Flow, 7, 7, 0, "abc def\n        ghi jkl\n        mno pqr\n        stu vwx\n        yz\n"];
        yield 'positive initial indent' => [$plain, '', FoldMode::Flow, 10, 0, 8, "abc\ndef ghi\njkl mno\npqr stu\nvwx yz\n"];
        yield 'negative initial indent' => [$plain, '', FoldMode::Flow, 10, 0, -8, "abc def ghi jkl\nmno pqr\nstu vwx yz\n"];
        yield 'double spaces' => ['abc  def  ghi  jkl', '', FoldMode::Flow, 10, 0, 0, 'abc  def  ghi  jkl'];
        yield 'quoted wide' => [$quoted, '', FoldMode::Quoted, 20, 0, 0, "\"abc def ghi jkl\nmnopqrstuvwxyz\n\""];
        yield 'quoted multiple' => [$quoted, '', FoldMode::Quoted, 10, 0, 0, "\"abc def\nghi jkl\nmnopqrstu\\\nvwxyz\n\""];
        yield 'quoted short width' => [$quoted, '', FoldMode::Quoted, 3, 0, 0, "\"a\\\nbc\ndef\nghi\njkl\nmn\\\nop\\\nqr\\\nst\\\nuv\\\nwx\\\nyz\n\""];
        yield 'escape exceeds width' => ['"foo\U01234567"', '', FoldMode::Quoted, 10, 0, 0, '"foo\U01234567"'];
        yield 'escaped quote' => ['"01234567\""', '', FoldMode::Quoted, 10, 0, 0, "\"01234567\\\n\\\"\""];
        yield 'escaped quote at boundary' => ['"012345678\""', '', FoldMode::Quoted, 10, 0, 0, "\"012345678\\\n\\\"\""];
        yield 'adjacent escapes' => ['"0123\"\\\ \'"', '', FoldMode::Quoted, 10, 0, 0, "\"0123\\\"\\\\\n'\""];
        yield 'escaped slash before letter' => ['"######\\\P#"', '', FoldMode::Quoted, 10, 0, 0, "\"######\\\\\\\nP#\""];
        yield 'escape begins next line' => ['"1234567\\\ab"', '', FoldMode::Quoted, 10, 0, 0, "\"1234567\\\n\\\\ab\""];
        yield 'escaped space' => ['"1234567\ ab"', '', FoldMode::Quoted, 10, 0, 0, "\"1234567\\\n\\ ab\""];
        yield 'terminal whitespace' => ["\" \t \t \t \t \tnext \t\"", '', FoldMode::Quoted, 10, 0, 0, "\" \t \t \t \t \t\\\nnext \t\""];
        yield 'move quoted after long key' => ['"ab cd ef gh"', ' ', FoldMode::Quoted, 10, 6, 6, "\n \"ab cd ef\n gh\""];
        yield 'move plain after long key' => ['ab cd ef gh', ' ', FoldMode::Flow, 10, 6, 6, "\n ab cd ef\n gh"];
    }

    public function testDoesNotFoldMoreIndentedBlockLines(): void
    {
        $text = " leading text stays on its long line\n  normal text wraps here\n   another more-indented long line\n  end";
        $expected = " leading text stays on its long line\n  normal text\n  wraps here\n   another more-indented long line\n  end";

        $this->assertSame($expected, LineFolder::fold($text, '  ', FoldMode::Block, new DumpOptions(lineWidth: 14, minContentWidth: 0)));
    }

    public function testCountsUnicodeCodePointsWithoutSplittingTheirBytes(): void
    {
        $text = str_repeat("\u{e9}\u{1f600}", 12);
        $options = new DumpOptions(lineWidth: 8, minContentWidth: 0);
        $quoted = LineFolder::fold('"' . $text . '"', '  ', FoldMode::Quoted, $options, 0);
        $document = Yaml::parseDocument($quoted);
        $document->throwIfInvalid();

        $this->assertSame($text, $document->value->value);
        $this->assertStringContainsString("\\\n", $quoted);

        foreach (explode("\n", $quoted) as $line) {
            $this->assertLessThanOrEqual(8, mb_strlen($line, 'UTF-8'));
        }

        $plain = "\u{e9}\u{e9} \u{1f600}\u{1f600} abc";
        $this->assertSame("\u{e9}\u{e9} \u{1f600}\u{1f600}\nabc", LineFolder::fold($plain, '', FoldMode::Flow, new DumpOptions(lineWidth: 6, minContentWidth: 0)));
    }

    public function testReportsUnbreakableOverflowOnceAndPropagatesCallbackFailures(): void
    {
        $overflows = 0;
        $options = new DumpOptions(lineWidth: 5, minContentWidth: 0);
        $text = 'unbreakable  word';
        $this->assertSame($text, LineFolder::fold($text, '', FoldMode::Flow, $options, onOverflow: function () use (&$overflows): void {
            ++$overflows;
        }));
        $this->assertSame(1, $overflows);
        $failure = new RuntimeException('Formatter callback failed.');

        try {
            LineFolder::fold($text, '', FoldMode::Flow, $options, onOverflow: static fn () => throw $failure);
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);

            return;
        }

        $this->fail('The formatter callback exception was swallowed.');
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidFormattingDimensions(array $options): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DumpOptions(...$options);
    }

    /**
     * Supply dimensions outside their supported ranges.
     */
    public static function invalidOptions(): array
    {
        return [[['indent' => 0]], [['lineWidth' => -1]], [['minContentWidth' => -1]], [['doubleQuotedMinMultilineLength' => -1]], [['maxDepth' => 0]]];
    }
}
