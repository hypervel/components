<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunctions;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;
use function strlen;

class ExpressionTest extends TestCase
{
    public function testCompilesAndSearchesAnExpression(): void
    {
        $expression = Expression::compile('people[?age > `30`].name');

        $this->assertSame('people[?age > `30`].name', $expression->source);
        $this->assertFalse($expression->associative);
        $this->assertSame(['ann'], $expression->search([
            'people' => [
                ['name' => 'ann', 'age' => 41],
                ['name' => 'bob', 'age' => 29],
            ],
        ]));
    }

    public function testRestoresACompiledAst(): void
    {
        $functions = new ExpressionFunctions;
        $compiled = Expression::compile('a.b', associative: true, functions: $functions);
        $restored = Expression::fromAst($compiled->source, $compiled->ast, associative: true, functions: $functions);

        $this->assertSame(1, $restored->search(['a' => ['b' => 1]]));
        $this->assertSame('a.b', $restored->source);
        $this->assertTrue($restored->associative);
        $this->assertSame($functions, $restored->functions);
    }

    public function testAttachesTheSyntaxErrorWithItsPosition(): void
    {
        $exception = null;

        try {
            Expression::compile('a || ,b');
        } catch (InvalidExpressionException $exception) {
        }

        $this->assertInstanceOf(InvalidExpressionException::class, $exception);
        $this->assertSame(['The :attribute field must contain valid JMESPath syntax.'], $exception->messages());
        $this->assertInstanceOf(SyntaxErrorException::class, $exception->getPrevious());
        $this->assertStringStartsWith("Syntax error at character 5\na || ,b\n     ^\n", $exception->getPrevious()->getMessage());
    }

    /**
     * @param list<string> $messages
     */
    #[DataProvider('invalidExpressionProvider')]
    public function testRejectsInvalidExpressions(
        string $source,
        array $messages,
        ExpressionLimits $limits = new ExpressionLimits,
        bool $associative = false,
    ): void {
        $exception = null;

        try {
            Expression::compile($source, $limits, $associative);
        } catch (InvalidExpressionException $exception) {
        }

        $this->assertInstanceOf(InvalidExpressionException::class, $exception);
        $this->assertSame('The JMESPath expression is invalid.', $exception->getMessage());
        $this->assertSame($messages, $exception->messages());
    }

    /**
     * Return expressions that fail each compile-time check.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2?: ExpressionLimits, 3?: bool}>
     */
    public static function invalidExpressionProvider(): iterable
    {
        yield 'empty' => ['', ['The :attribute field must contain a valid UTF-8 JMESPath expression.']];
        yield 'invalid UTF-8' => ["a.\xFF", ['The :attribute field must contain a valid UTF-8 JMESPath expression.']];
        yield 'too many bytes' => ['abcdef', ['The :attribute expression may not be greater than [5] bytes.'], new ExpressionLimits(bytes: 5)];
        yield 'too many bytes of invalid UTF-8' => [str_repeat("\xFF", 6), ['The :attribute expression may not be greater than [5] bytes.'], new ExpressionLimits(bytes: 5)];
        yield 'syntax' => ['a.[', ['The :attribute field must contain valid JMESPath syntax.']];
        yield 'too deeply nested' => ['((a))', ['The :attribute expression may not nest more than [2] levels.'], new ExpressionLimits(depth: 2)];
        yield 'left-associated chain too deep' => ['a.b.c', ['The :attribute expression may not nest more than [2] levels.'], new ExpressionLimits(depth: 2)];
        yield 'too many nodes' => ['a.b', ['The :attribute expression may not contain more than [2] AST nodes.'], new ExpressionLimits(nodes: 2)];
        yield 'unknown function' => ['custom(a)', ['The :attribute expression function [custom] is not supported.']];
        yield 'fixed arity' => ['abs(a, b)', ['The :attribute expression function [abs] requires exactly [1] argument; [2] given.']];
        yield 'fixed arity of two' => ['contains(a)', ['The :attribute expression function [contains] requires exactly [2] arguments; [1] given.']];
        yield 'variadic minimum' => ['merge()', ['The :attribute expression function [merge] requires at least [1] argument; [0] given.']];
        yield 'zero slice step' => ['a[::0]', ['The :attribute expression slice step may not be zero.']];
        yield 'non-finite literal' => ['`1e400`', ['The :attribute expression contains an invalid literal value.']];
        yield 'literal larger than the source' => ['`[1e2,1e2]`', ['The :attribute expression contains a literal greater than [12] bytes.'], new ExpressionLimits(bytes: 12)];
        yield 'every message collected' => ['custom(a[::0])', [
            'The :attribute expression function [custom] is not supported.',
            'The :attribute expression slice step may not be zero.',
        ]];
        yield 'associative integer-keyed literal' => ['`[{"0":"a","x":"b"}]`', ['The :attribute expression contains an invalid literal value.'], new ExpressionLimits, true];
        yield 'associative integer-like key' => ['{"200": a}', ['The :attribute expression multi-select key [200] cannot be used in associative mode.'], new ExpressionLimits, true];
        yield 'associative zero key' => ['{"0": a}', ['The :attribute expression multi-select key [0] cannot be used in associative mode.'], new ExpressionLimits, true];
        yield 'object null-byte key' => ['{"\u0000a": a}', ['The :attribute expression multi-select key may not start with a null byte.']];
    }

    public function testAcceptsRepresentableNames(): void
    {
        $this->assertEquals((object) ['0' => 1], Expression::compile('{"0": a}')->search(['a' => 1]));
        $this->assertSame(['05' => 1, '-0' => 2], Expression::compile('{"05": a, "-0": b}', associative: true)->search(['a' => 1, 'b' => 2]));
    }

    public function testMeasuresNonAsciiLiteralsByTheirUtf8Bytes(): void
    {
        $source = "`\"\u{00E9}\u{00E9}\"`";

        $this->assertSame("\u{00E9}\u{00E9}", Expression::compile($source, new ExpressionLimits(bytes: 8))->search(null));
    }

    public function testEstimatesTheBytesItRetains(): void
    {
        $source = '{id: id, tags: `{"k": ["vw"]}`}';

        // Five nodes, the names "id", "id" and "tags", and the literal's three values with their key and string bytes.
        $this->assertSame(strlen($source) + 5 * 1_024 + 8 + 3 * 128 + 3, Expression::compile($source)->weight());
    }
}
