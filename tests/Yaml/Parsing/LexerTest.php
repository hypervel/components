<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Parsing\Lexer;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function ini_set;
use function iterator_to_array;
use function str_repeat;

class LexerTest extends TestCase
{
    #[DataProvider('tokenStreams')]
    public function testProducesOrderedTokens(string $source, array $expected): void
    {
        $this->assertSame($expected, iterator_to_array(Lexer::lex($source)));
    }

    /**
     * Provide lexical boundaries and document-marker regressions.
     */
    public static function tokenStreams(): iterable
    {
        yield 'empty' => ['', []];
        yield 'quoted unindent with CRLF' => ["- \"\r\nx\"", [Lexer::DOCUMENT, '-', ' ', '"', "\r\n", Lexer::SCALAR, 'x"']];
        yield 'unterminated quoted scalar' => ["key: \"missing closing quote\n", [Lexer::DOCUMENT, Lexer::SCALAR, 'key', ':', ' ', "\"missing closing quote\n"]];
        yield 'plain scalar before comment' => ["foo\r\n# bar", [Lexer::DOCUMENT, Lexer::SCALAR, 'foo', "\r\n", '# bar']];
        yield 'colon after flow key' => ['[[], :@]', [Lexer::DOCUMENT, '[', '[', ']', ',', ' ', Lexer::SCALAR, ':@', ']']];
        yield 'flow comma at end of input' => ['[a,', [Lexer::DOCUMENT, '[', Lexer::SCALAR, 'a', ',']];

        foreach (['"', "'"] as $quote) {
            yield "compact quoted sequence {$quote}" => [
                "[{$quote}a{$quote},{$quote}b{$quote},{$quote}c{$quote}]",
                [Lexer::DOCUMENT, '[', "{$quote}a{$quote}", ',', "{$quote}b{$quote}", ',', "{$quote}c{$quote}", ']'],
            ];
        }

        yield 'unindented flow comment' => ["- {\n#c\n  }", [Lexer::DOCUMENT, '-', ' ', '{', "\n", '#c', "\n", '  ', '}']];
        yield 'indent reset between documents' => [" :\n...\n{\n}", [Lexer::DOCUMENT, ' ', ':', "\n", '...', "\n", Lexer::DOCUMENT, '{', "\n", '}']];
        yield 'empty start documents' => ["---\n---\n---\n---", [Lexer::DOCUMENT, '---', "\n", '---', "\n", '---', "\n", '---']];
        yield 'document suffixes without documents' => ["...\n...\n...\n...", ['...', "\n", '...', "\n", '...', "\n", '...']];
        yield 'end marker comments' => ["... # c\n# d\n... \n", ['...', ' ', '# c', "\n", '# d', "\n", '...', ' ', "\n"]];

        foreach (['--.', '-.-', '-..', '.--', '.-.', '..-'] as $prefix) {
            yield "mixed punctuation {$prefix}" => ["{$prefix} hello", [Lexer::DOCUMENT, Lexer::SCALAR, "{$prefix} hello"]];
        }

        yield 'mixed punctuation at end' => ['-.-', [Lexer::DOCUMENT, Lexer::SCALAR, '-.-']];
        yield 'mixed punctuation before newline' => ["-..\n", [Lexer::DOCUMENT, Lexer::SCALAR, '-..', "\n"]];
        yield 'mixed plain continuation' => ["first\n-.. hello", [Lexer::DOCUMENT, Lexer::SCALAR, "first\n-.. hello"]];
        yield 'mixed double-quoted continuation' => ["\"first\n-.. hello\"", [Lexer::DOCUMENT, "\"first\n-.. hello\""]];
        yield 'mixed single-quoted continuation' => ["'first\n.-. hello'", [Lexer::DOCUMENT, "'first\n.-. hello'"]];
        yield 'mixed flow continuation' => ["[\n-.. hello\n]", [Lexer::DOCUMENT, '[', "\n", Lexer::SCALAR, '-.. hello', "\n", ']']];
        yield 'marker prefix without separation' => ['---hello ...hello', [Lexer::DOCUMENT, Lexer::SCALAR, '---hello ...hello']];
        yield 'midline punctuation' => ['first --. hello', [Lexer::DOCUMENT, Lexer::SCALAR, 'first --. hello']];
        yield 'tab-separated marker' => ["---\t# hello\n", [Lexer::DOCUMENT, '---', "\t", '# hello', "\n"]];
        yield 'marker ends plain scalar' => ["first\n---\nsecond", [Lexer::DOCUMENT, Lexer::SCALAR, 'first', "\n", '---', "\n", Lexer::SCALAR, 'second']];
        yield 'marker ends flow collection' => ["[\n---\n", [Lexer::DOCUMENT, '[', "\n", Lexer::FLOW_END, '---', "\n"]];
        yield 'UTF-8 BOM' => [Lexer::BOM . 'hello', [Lexer::BOM, Lexer::DOCUMENT, Lexer::SCALAR, 'hello']];
        yield 'nonbreaking space inside anchor' => ["&a\u{00a0}b value", [Lexer::DOCUMENT, "&a\u{00a0}b", ' ', Lexer::SCALAR, 'value']];
        yield 'non-ASCII separators remain content' => ["a\u{0085}b\u{2028}c\u{2029}d", [Lexer::DOCUMENT, Lexer::SCALAR, "a\u{0085}b\u{2028}c\u{2029}d"]];

        foreach (["\n", "\r\n", "\r"] as $index => $break) {
            foreach (['"', "'"] as $quote) {
                $scalar = "{$quote}abc{$break}   {$quote}";

                yield "closing quote after indentation {$quote} {$index}" => [
                    "- {$scalar}{$break}- next",
                    [Lexer::DOCUMENT, '-', ' ', $scalar, $break, '-', ' ', Lexer::SCALAR, 'next'],
                ];
            }

            yield "physical break {$index}" => ["--- # start{$break}key: value{$break}... # end{$break}", [Lexer::DOCUMENT, '---', ' ', '# start', $break, Lexer::SCALAR, 'key', ':', ' ', Lexer::SCALAR, 'value', $break, '...', ' ', '# end', $break]];
            yield "block scalar break {$index}" => ["|{$break}  hello{$break}", [Lexer::DOCUMENT, '|', $break, Lexer::SCALAR, "  hello{$break}"]];
            yield "explicit indentation retains content spaces {$index}" => ["|2{$break}    first{$break}   {$break}  {$break}", [Lexer::DOCUMENT, '|2', $break, Lexer::SCALAR, "    first{$break}   {$break}", '  ', $break]];
        }

        yield 'strip retains spaces after explicit indentation' => ["|2-\n    first\n   \n", [Lexer::DOCUMENT, '|2-', "\n", Lexer::SCALAR, "    first\n   \n"]];
        yield 'keep retains blank lines too' => ["|2+\n    first\n   \n  \n", [Lexer::DOCUMENT, '|2+', "\n", Lexer::SCALAR, "    first\n   \n  \n"]];
        yield 'nested folded explicit indentation' => ["- >2\n    first\n   \n", [Lexer::DOCUMENT, '-', ' ', '>2', "\n", Lexer::SCALAR, "    first\n   \n"]];
        yield 'trailing comment stays outside explicit scalar' => ["key: |2\n    first\n   \n # end\n", [Lexer::DOCUMENT, Lexer::SCALAR, 'key', ':', ' ', '|2', "\n", Lexer::SCALAR, "    first\n   \n", ' ', '# end', "\n"]];
    }

    public function testRecognizesLongDirectivesAndTagsWithoutExhaustingTheRegexStack(): void
    {
        $name = str_repeat('a', 300000);
        $directive = '%TAG !e! ' . $name;

        $this->assertSame(
            [$directive, "\n", Lexer::DOCUMENT, '---', "\n", Lexer::SCALAR, 'x', "\n"],
            iterator_to_array(Lexer::lex($directive . "\n---\nx\n")),
        );
        $this->assertSame(
            [Lexer::DOCUMENT, '!' . $name, ' ', Lexer::SCALAR, 'x'],
            iterator_to_array(Lexer::lex('!' . $name . ' x')),
        );
    }

    #[DataProvider('regexFailures')]
    public function testReportsRegexEngineFailureInsteadOfChangingTokenization(string $source): void
    {
        $previous = ini_set('pcre.backtrack_limit', '1');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backtrack limit exhausted');

        try {
            iterator_to_array(Lexer::lex($source));
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    /**
     * Exercise the directive and indicator checks through normal tokenization.
     */
    public static function regexFailures(): iterable
    {
        yield 'directive' => ["%TAG !e! tag:example.com,2000:app/\n---\nx\n"];
        yield 'indicator' => ['!foo x'];
    }

    public function testGeneratorsKeepIndependentStateWhenInterleaved(): void
    {
        $first = Lexer::lex('a: [b, c]');
        $second = Lexer::lex('- d');
        $firstTokens = [];
        $secondTokens = [];

        while ($first->valid() || $second->valid()) {
            if ($first->valid()) {
                $firstTokens[] = $first->current();
                $first->next();
            }

            if ($second->valid()) {
                $secondTokens[] = $second->current();
                $second->next();
            }
        }

        $this->assertSame([Lexer::DOCUMENT, Lexer::SCALAR, 'a', ':', ' ', '[', Lexer::SCALAR, 'b', ',', ' ', Lexer::SCALAR, 'c', ']'], $firstTokens);
        $this->assertSame([Lexer::DOCUMENT, '-', ' ', Lexer::SCALAR, 'd'], $secondTokens);
    }
}
