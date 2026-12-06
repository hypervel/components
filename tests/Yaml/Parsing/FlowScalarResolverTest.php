<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function json_decode;
use function mb_check_encoding;
use function strlen;
use function substr;

class FlowScalarResolverTest extends TestCase
{
    #[DataProvider('scalarValues')]
    public function testResolvesScalarText(string $source, string $expected, ScalarStyle $style): void
    {
        $scalar = $this->scalar($source);
        $resolved = $scalar->resolve();

        $this->assertSame($expected, $resolved['value']);
        $this->assertSame($style, $resolved['style']);
        $this->assertSame([0, strlen($scalar->source), strlen($scalar->toSource())], $resolved['range']);
    }

    /**
     * Provide scalar styles, escapes and physical line-folding boundaries.
     */
    public static function scalarValues(): iterable
    {
        yield 'plain' => ['text', 'text', ScalarStyle::Plain];
        yield 'single quoted' => ["'here''s to \"quotes\"'", 'here\'s to "quotes"', ScalarStyle::SingleQuoted];
        yield 'single quotes keep backslashes' => ["'a\\b'", 'a\b', ScalarStyle::SingleQuoted];
        yield 'empty single quoted' => ["''", '', ScalarStyle::SingleQuoted];
        yield 'empty double quoted' => ['""', '', ScalarStyle::DoubleQuoted];
        yield 'three terminal single quotes' => ["'abc'''", "abc'", ScalarStyle::SingleQuoted];
        yield 'even terminal backslashes' => ['"abc\\\"', 'abc\\', ScalarStyle::DoubleQuoted];
        yield 'escaped quote with delimiter' => ['"abc\""', 'abc"', ScalarStyle::DoubleQuoted];
        yield 'all named escapes' => ['"\0\a\b\e\f\n\r\t\v\N\_\L\P\ \"\/\\\\' . "\\\t" . '"', "\0\x07\x08\x1b\x0c\n\r\t\x0b\u{0085}\u{00a0}\u{2028}\u{2029} \"/\\\t", ScalarStyle::DoubleQuoted];
        yield 'hex and Unicode escapes' => ['"\x41\u00E9\U0001F600"', "Aé\u{1F600}", ScalarStyle::DoubleQuoted];
        yield 'surrogate pair' => ['"\uD83D\uDE00"', "\u{1F600}", ScalarStyle::DoubleQuoted];
        yield 'largest surrogate pair' => ['"\uDBFF\uDFFF"', "\u{10FFFF}", ScalarStyle::DoubleQuoted];
        yield 'escaped null before text' => ['"\x00value"', "\0value", ScalarStyle::DoubleQuoted];
        yield 'escaped newline is not physical' => ['"a\nb"', "a\nb", ScalarStyle::DoubleQuoted];
        yield 'non-ASCII separators stay literal' => ["\"a\u{0085}b\u{2028}c\u{2029}d\"", "a\u{0085}b\u{2028}c\u{2029}d", ScalarStyle::DoubleQuoted];

        foreach (["\n", "\r\n", "\r"] as $index => $break) {
            yield "plain folding {$index}" => ["one \t{$break}  two{$break} \t{$break} three", "one two\nthree", ScalarStyle::Plain];
            yield "single quoted folding {$index}" => ["' one \t{$break}  two{$break}{$break} three '", " one two\nthree ", ScalarStyle::SingleQuoted];
            yield "double quoted folding {$index}" => ["\" one \t{$break}  two{$break}{$break} three \"", " one two\nthree ", ScalarStyle::DoubleQuoted];
            yield "leading whitespace before folded break {$index}" => ["\" \t{$break}b\"", ' b', ScalarStyle::DoubleQuoted];
            yield "escaped whitespace before folded break {$index}" => ["\"a\\ \\t \t{$break} b\"", "a \t b", ScalarStyle::DoubleQuoted];
            yield "newline only single quoted {$index}" => ["'{$break}'", ' ', ScalarStyle::SingleQuoted];
            yield "newline only double quoted {$index}" => ["\"{$break}\"", ' ', ScalarStyle::DoubleQuoted];
            yield "escaped break {$index}" => ["\"a\\{$break}  b\"", 'ab', ScalarStyle::DoubleQuoted];
            yield "escaped break preserves preceding spaces {$index}" => ["\"a \t\\{$break}  b\"", "a \tb", ScalarStyle::DoubleQuoted];
            yield "escaped break before blank line {$index}" => ["\"a\\{$break}{$break}b\"", "a\nb", ScalarStyle::DoubleQuoted];
            yield "escaped break before two blank lines {$index}" => ["\"a\\{$break}{$break}{$break}b\"", "a\n\nb", ScalarStyle::DoubleQuoted];
            yield "escaped break before whitespace-only line {$index}" => ["\"a\\{$break} \t{$break} b\"", "a\nb", ScalarStyle::DoubleQuoted];
            yield "escaped break before closing delimiter {$index}" => ["\"a\\{$break}{$break}\"", "a\n", ScalarStyle::DoubleQuoted];
            yield "escaped breaks followed by escaped space {$index}" => ["\"a\\{$break}{$break}\\ b\"", "a\n b", ScalarStyle::DoubleQuoted];
        }
    }

    #[DataProvider('publishedCases')]
    public function testMatchesIndependentScalarFixtures(string $case, ?string $key = null): void
    {
        $directory = __DIR__ . '/../Fixtures/Conformance/' . $case;
        $source = file_get_contents($directory . '/in.yaml');
        $expected = json_decode(file_get_contents($directory . '/expected.json'), true, flags: JSON_THROW_ON_ERROR)[0];

        $this->assertSame($key === null ? $expected : $expected[$key], $this->scalar($source, $key === null ? [] : [['value', 0]])->resolve()['value']);
    }

    /**
     * Provide published quoted scalar examples with independent expected values.
     */
    public static function publishedCases(): iterable
    {
        foreach (['4GC6', 'PRH3', '7A4E', 'NP9H', 'Q8AD'] as $case) {
            yield $case => [$case];
        }

        yield '3UYS' => ['3UYS', 'escaped slash'];
    }

    #[DataProvider('invalidScalars')]
    public function testRecoversCompleteTextAndBoundedDiagnostics(string $source, string $expected, array $codes): void
    {
        $scalar = $this->scalar($source);
        $errors = [];
        $result = $scalar->resolve(strict: false, onError: function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertSame($expected, $result['value']);
        $this->assertSame($codes, array_column($errors, 'code'));

        foreach ($errors as $error) {
            $this->assertGreaterThanOrEqual(0, $error->range[0]);
            $this->assertLessThanOrEqual(strlen($source), $error->range[1]);
            $this->assertTrue(mb_check_encoding(substr($source, 0, $error->range[0]), 'UTF-8'));
            $this->assertTrue(mb_check_encoding(substr($source, 0, $error->range[1]), 'UTF-8'));

            if ($error->code === 'MISSING_CHAR') {
                $this->assertSame([strlen($source), strlen($source)], $error->range);
            }
        }
    }

    /**
     * Provide invalid terminators and escapes whose spelling must survive recovery.
     */
    public static function invalidScalars(): iterable
    {
        yield 'single quote only' => ["'", '', ['MISSING_CHAR']];
        yield 'double quote only' => ['"', '', ['MISSING_CHAR']];
        yield 'unterminated single quoted' => ["'abc", 'abc', ['MISSING_CHAR']];
        yield 'unterminated double quoted' => ['"abc', 'abc', ['MISSING_CHAR']];
        yield 'single quoted final UTF-8 character' => ["'café", 'café', ['MISSING_CHAR']];
        yield 'double quoted final UTF-8 character' => ['"café', 'café', ['MISSING_CHAR']];
        yield 'escaped terminal single quote' => ["'abc''", "abc'", ['MISSING_CHAR']];
        yield 'escaped terminal double quote' => ['"abc\"', 'abc"', ['MISSING_CHAR']];
        yield 'dangling backslash' => ['"abc\\', 'abc\\', ['BAD_DQ_ESCAPE', 'MISSING_CHAR']];
        yield 'invalid escape' => ['"\q"', '\q', ['BAD_DQ_ESCAPE']];
        yield 'invalid hex digit' => ['"\xq-"', '\xq-', ['BAD_DQ_ESCAPE']];
        yield 'truncated hex with delimiter' => ['"\x0"', '\x0', ['BAD_DQ_ESCAPE']];
        yield 'truncated Unicode with delimiter' => ['"\u12"', '\u12', ['BAD_DQ_ESCAPE']];
        yield 'truncated Unicode at EOF' => ['"\u12', '\u12', ['BAD_DQ_ESCAPE', 'MISSING_CHAR']];
        yield 'isolated high surrogate' => ['"\uD800"', '\uD800', ['BAD_DQ_ESCAPE']];
        yield 'isolated low surrogate' => ['"\uDC00"', '\uDC00', ['BAD_DQ_ESCAPE']];
        yield 'high surrogate before ordinary code point' => ['"\uD800\u0041"', '\uD800A', ['BAD_DQ_ESCAPE']];
        yield 'non-JSON surrogate escape' => ['"\U0000D800"', '\U0000D800', ['BAD_DQ_ESCAPE']];
        yield 'out-of-range code point' => ['"\U00110000"', '\U00110000', ['BAD_DQ_ESCAPE']];
        yield 'largest eight-digit code point' => ['"\UFFFFFFFF"', '\UFFFFFFFF', ['BAD_DQ_ESCAPE']];
        yield 'UTF-8 unknown escape' => ['"\é"', '\é', ['BAD_DQ_ESCAPE']];
        yield 'UTF-8 invalid hex payload' => ['"\x€"', '\x€', ['BAD_DQ_ESCAPE']];
        yield 'reserved plain start' => ['@text', '@text', ['BAD_SCALAR_START']];
    }

    public function testRetainsQuotedValueAndTrailingCommentRanges(): void
    {
        $source = "key: \"café\" # note\r\n";
        $scalar = $this->scalar($source, [['value', 0]]);
        $resolved = $scalar->resolve();

        $this->assertSame('café', $resolved['value']);
        $this->assertSame(' note', $resolved['comment']);
        $this->assertSame([5, 12, strlen($source)], $resolved['range']);
        $this->assertSame(substr($source, 5), $scalar->toSource());
    }

    public function testEmptyPlainTokenResolvesWithoutInventingText(): void
    {
        $scalar = new FlowScalar(TokenType::Scalar, 4, 0, '');

        $this->assertSame(['value' => '', 'style' => ScalarStyle::Plain, 'comment' => '', 'range' => [4, 4, 4]], $scalar->resolve());
    }

    public function testThrowsOnUnterminatedEscapedQuoteWithoutAHandler(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Missing closing');

        $this->scalar('"abc\"')->resolve(strict: false);
    }

    public function testPropagatesDiagnosticCallbackExceptions(): void
    {
        $exception = new RuntimeException('Application diagnostic handler failed.');

        try {
            $this->scalar('"\q"')->resolve(onError: static fn () => throw $exception);
            $this->fail('The diagnostic callback exception was not propagated.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    /**
     * Read a scalar from its actual syntax tree.
     */
    private function scalar(string $source, array $path = []): FlowScalar
    {
        foreach ((new Parser)->parse($source) as $token) {
            if ($token instanceof Document) {
                $scalar = $token->itemAtPath($path)->value;
                $this->assertInstanceOf(FlowScalar::class, $scalar);

                return $scalar;
            }
        }

        $this->fail('No scalar document was parsed.');
    }
}
