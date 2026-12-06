<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function json_decode;
use function str_repeat;
use function strlen;
use function strpos;
use function substr;

class BlockScalarResolverTest extends TestCase
{
    #[DataProvider('scalarValues')]
    public function testResolvesScalarText(string $source, string $expected): void
    {
        $scalar = $this->scalar($source);
        $resolved = $scalar->resolve(atRoot: true);

        $this->assertSame($expected, $resolved['value']);
        $this->assertSame($source[0] === '|' ? ScalarStyle::Literal : ScalarStyle::Folded, $resolved['style']);
        $this->assertSame([0, strlen($scalar->toSource()), strlen($scalar->toSource())], $resolved['range']);
    }

    /**
     * Provide block text, indentation, folding and chomping boundaries.
     */
    public static function scalarValues(): iterable
    {
        yield 'literal' => ["|\n  one\n  two\n", "one\ntwo\n"];
        yield 'folded' => [">\n  one\n  two\n", "one two\n"];
        yield 'root without indentation' => ["|\ntext\n", "text\n"];
        yield 'literal blank content' => ["|\n \n  \n  literal\n   \n  \n  text\n", "\n\nliteral\n \n\ntext\n"];
        yield 'folded paragraphs' => [">\n\n folded\n line\n\n next\n line\n   * bullet\n\n   * list\n   * lines\n\n last\n line\n", "\nfolded line\nnext line\n  * bullet\n\n  * list\n  * lines\n\nlast line\n"];
        yield 'folded leading whitespace' => [">2-\n\n    \n  text\n", "\n  \ntext"];
        yield 'folded meaningful blank line' => [">2\n  one\n   \n  two\n", "one\n \ntwo\n"];
        yield 'folded tabs are content' => [">\n  foo \n \n  \t bar\n\n  baz\n", "foo \n\n\t bar\n\nbaz\n"];
        yield 'keep inferred empty lines' => ["|+\n   \n\n     \n", "\n\n\n"];
        yield 'strip inferred empty lines' => ["|-\n   \n\n     \n", ''];
        yield 'clip inferred empty lines' => ["|\n   \n\n     \n", ''];
        yield 'keep empty body' => ["|+\n", ''];
        yield 'keep header without newline' => ['|1+', ''];
        yield 'empty header' => ['|', ''];
        yield 'clip content at EOF' => ["|\n  foo", "foo\n"];
        yield 'keep content at EOF' => ["|+\n  foo", "foo\n"];
        yield 'strip content at EOF' => ["|-\n  foo", 'foo'];
        yield 'keep inferred spaces at EOF' => ["|+\n   ", "\n"];
        yield 'clip inferred spaces at EOF' => ["|\n   ", ''];
        yield 'keep trailing lines' => ["|+\n  text\n\n  \n", "text\n\n\n"];
        yield 'clip trailing lines' => ["|\n  text\n\n  \n", "text\n"];
        yield 'strip trailing lines' => ["|-\n  text\n\n  \n", 'text'];
        yield 'both header indicator orders' => ["|+2\n    \n", "  \n"];
        yield 'non-ASCII separators remain text' => ["|\n  a\u{0085}b\u{2028}c\u{2029}d\n", "a\u{0085}b\u{2028}c\u{2029}d\n"];

        foreach (['|' => 'literal', '>' => 'folded'] as $style => $name) {
            foreach (['-' => '', '' => "\n", '+' => "\n"] as $chomp => $ending) {
                yield "{$name} explicit all-space {$chomp}" => ["{$style}2{$chomp}\n    \n", '  ' . $ending];
                yield "{$name} explicit all-space EOF {$chomp}" => ["{$style}2{$chomp}\n    ", '  ' . $ending];
                yield "{$name} trailing spaces below first text indent {$chomp}" => ["{$style}2{$chomp}\n    foo\n   \n", "  foo\n " . $ending];
            }
        }

        foreach (["\r\n", "\r"] as $index => $break) {
            yield "physical literal break {$index}" => ["|2{$break}    first{$break}   {$break}", "  first\n \n"];
            yield "physical folded break {$index}" => [">{$break}  one{$break}  two{$break}{$break}  three{$break}", "one two\nthree\n"];
            yield "physical empty keep break {$index}" => ["|+{$break}   {$break}{$break}     {$break}", "\n\n\n"];
        }
    }

    #[DataProvider('publishedCases')]
    public function testMatchesIndependentScalarFixtures(string $case, array $path, ?string $key): void
    {
        $directory = __DIR__ . '/../Fixtures/Conformance/' . $case;
        $source = file_get_contents($directory . '/in.yaml');
        $expected = json_decode(file_get_contents($directory . '/expected.json'), true, flags: JSON_THROW_ON_ERROR)[0];
        $expected = $key === null ? $expected : $expected[$key];

        $this->assertSame($expected, $this->scalar($source, $path)->resolve(atRoot: $path === [])['value']);
    }

    /**
     * Provide published whitespace and EOF expectations without altering their bytes.
     */
    public static function publishedCases(): iterable
    {
        yield 'EOF trailing content spaces' => ['L24T/01', [['value', 0]], 'foo'];
        yield 'EOF inferred blank line' => ['JEF9/02', [['value', 0]], '0'];
        yield 'EOF header only' => ['2G84/03', [], null];
        yield 'keep trailing content spaces' => ['6FWR', [], null];
        yield 'folding around indented lines' => ['MJS9', [], null];
    }

    public function testPreservesNestedSourceRangesAndHeaderComments(): void
    {
        $source = "key: |2 # café\r\n    foo\r\n   \r\n # after\r\n";
        $scalar = $this->scalar($source, [['value', 0]]);
        $resolved = $scalar->resolve();
        $end = strpos($source, ' # after');

        $this->assertSame("  foo\n \n", $resolved['value']);
        $this->assertSame(' café', $resolved['comment']);
        $this->assertSame([5, $end, $end], $resolved['range']);
        $this->assertSame(substr($source, 5, $end - 5), $scalar->toSource());
    }

    public function testReportsMissingCommentSeparationOnlyInStrictMode(): void
    {
        $scalar = $this->scalar("|# comment\n  value\n");
        $errors = [];
        $resolved = $scalar->resolve(onError: function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertSame('MISSING_CHAR', $errors[0]->code);
        $this->assertSame([1, 10], $errors[0]->range);
        $this->assertSame(' comment', $resolved['comment']);
        $this->assertSame($resolved, $scalar->resolve(strict: false));
    }

    #[DataProvider('invalidScalars')]
    public function testRecoversTextWhileReportingScalarErrors(string $source, string $expected, array $codes): void
    {
        $scalar = $this->scalar($source);
        $errors = [];
        $resolved = $scalar->resolve(onError: function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertSame($expected, $resolved['value']);
        $this->assertSame($codes, array_column($errors, 'code'));

        foreach ($errors as $error) {
            $this->assertGreaterThanOrEqual(0, $error->range[0]);
            $this->assertLessThanOrEqual(strlen($source), $error->range[1]);
        }
    }

    /**
     * Provide reachable malformed header and indentation cases.
     */
    public static function invalidScalars(): iterable
    {
        yield 'zero indentation indicator' => ["|0\n  text\n", "text\n", ['UNEXPECTED_TOKEN']];
        yield 'repeated indentation indicator' => ["|22\n  text\n", "text\n", ['UNEXPECTED_TOKEN']];
        yield 'repeated chomping indicator' => ["|++\n  text\n", "text\n", ['UNEXPECTED_TOKEN']];
        yield 'leading blank line over-indented' => ["|\n    \n  text\n", "  \ntext\n", ['MISSING_CHAR']];
        yield 'unindented collection value' => ["|\ntext\n", "text\n", ['BAD_INDENT']];
        yield 'under-indented tab' => ["|2\n  text\n \t\n", "text\n\t\n", ['BAD_INDENT']];
    }

    public function testValidatesIndentationOfSuppliedScalarTokens(): void
    {
        $scalar = new BlockScalar(0, 0, [
            new SourceToken(TokenType::BlockScalarHeader, 0, 0, '|2'),
            new SourceToken(TokenType::Newline, 2, 0, "\n"),
        ]);
        $scalar->source = "  first\r\n text";
        $errors = [];
        $resolved = $scalar->resolve(onError: function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertSame("first\ntext\n", $resolved['value']);
        $this->assertSame('BAD_INDENT', $errors[0]->code);
        $this->assertSame([13, 17], $errors[0]->range);
    }

    public function testThrowsWhenNoDiagnosticHandlerIsSupplied(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('extra characters');

        $this->scalar("|0\n  text\n")->resolve();
    }

    public function testHeaderDiagnosticsRetainTheRangeWithoutEmbeddingTheToken(): void
    {
        $header = '|' . str_repeat('+', 1024);
        $errors = [];
        $this->scalar($header . "\n  text\n")->resolve(onError: static function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertCount(1, $errors);
        $this->assertSame('Block scalar header includes extra characters.', $errors[0]->message);
        $this->assertSame([2, strlen($header)], $errors[0]->range);
    }

    public function testPropagatesDiagnosticCallbackExceptions(): void
    {
        $exception = new RuntimeException('Application diagnostic handler failed.');

        try {
            $this->scalar("|0\n  text\n")->resolve(onError: static fn () => throw $exception);
            $this->fail('The diagnostic callback exception was not propagated.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    /**
     * Read a scalar from its actual syntax tree.
     */
    private function scalar(string $source, array $path = []): BlockScalar
    {
        foreach ((new Parser)->parse($source) as $token) {
            if ($token instanceof Document) {
                $scalar = $token->itemAtPath($path)->value;
                $this->assertInstanceOf(BlockScalar::class, $scalar);

                return $scalar;
            }
        }

        $this->fail('No scalar document was parsed.');
    }
}
