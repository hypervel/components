<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\Lexer;
use Hypervel\JmesPath\Parser;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function restore_error_handler;
use function set_error_handler;
use function str_repeat;

class ParserTest extends TestCase
{
    #[DataProvider('invalidExpressionProvider')]
    public function testHandlesInvalidExpressions(string $expr, string $msg): void
    {
        $p = new Parser(new Lexer);

        $this->expectException(SyntaxErrorException::class);
        $this->expectExceptionMessage($msg);

        $p->parse($expr);
    }

    /**
     * Return invalid expressions and the start of their syntax error messages.
     *
     * @return list<array{string, string}>
     */
    public static function invalidExpressionProvider(): array
    {
        return [
            ['', 'Unexpected "eof" token'],
            ['.bar', 'Syntax error at character 0'],
            ['a,', 'Syntax error at character 1'],
            ['(length)(@)', 'Invalid function name'],
            ['("length")(@)', 'Invalid function name'],
            ['a[:::]', "Syntax error at character 4\na[:::]\n    ^"],
            ["a ||\n,b", "Syntax error at character 5\n,b\n^"],
            ["a ||\r,b", "Syntax error at character 5\n,b\n^"],
            ["a ||\r\n\t,b", "Syntax error at character 7\n\t,b\n\t^"],
            ['"界".1', "Syntax error at character 4\n\"界\".1\n     ^"],
            ['a.,', 'Syntax error at character 2'],
            ['=', 'Syntax error at character 0'],
            ['<', 'Syntax error at character 0'],
            ['>', 'Syntax error at character 0'],
            ['|', 'Syntax error at character 0'],
            ['@(foo)', 'Invalid function name'],
            ['`"not_a_function"`(@)', 'Invalid function name'],
            ["'not_a_function'(@)", 'Invalid function name'],
            ['@=', 'Did not reach the end of the token stream'],
            ['$foo = bar', 'Did not reach the end of the token stream'],
            ['$foo $bar', 'Did not reach the end of the token stream'],
            ['$', 'Syntax error at character 0'],
            ['$foo(@)', 'Invalid function name'],
            ['foo.$bar', 'found variable "bar"'],
            ['{$foo: bar}', 'found variable "foo"'],
            ['foo.let $a = bar in $a', 'A let expression is not allowed after a dot'],
            ['foo[*].let $a = bar in $a', 'A let expression is not allowed after a dot'],
            ['let $a bar in $a', 'Expected one of the following: assign; found identifier "bar"'],
            ['let $a = foo, bar in $a', 'Expected one of the following: variable; found identifier "bar"'],
            ['let $a = foo', 'Expected "in" after the let bindings'],
            ['let $a = foo in', 'Unexpected "eof" token'],
            ['`1` `2`', 'Did not reach the end of the token stream'],
            ['{a: @', 'Syntax error at character 5'],
            ['foo[-]', 'Syntax error at character 4'],
            ['foo =', 'Syntax error at character 4'],
            ['foo.`[1, 2]`', 'found literal "array"'],
            ['foo.`1e400`', 'found literal "INF"'],
            ['foo[`[1]`]', 'found literal "array"'],
            ['{`[1]`: a}', 'found literal "array"'],
            ['[0 `[1, 2]`]', 'found literal "array"'],
            ['== a', 'Syntax error at character 0'],
            ['a.==', 'Syntax error at character 2'],
            ["\"\u{00E9}\",", 'Syntax error at character 3'],
            ['contains(a b)', 'Expected one of the following: comma, rparen; found identifier "b"'],
            ['length(@,)', 'Syntax error at character 9'],
            ['[a b]', 'Expected one of the following: comma, rbracket; found identifier "b"'],
            ['{a: a b: b}', 'Expected one of the following: comma, rbrace; found identifier "b"'],
            ['foo[999999999999999999999999999999999999999]', 'Syntax error at character 4'],
        ];
    }

    #[DataProvider('invalidLedTokenProvider')]
    public function testInvalidExpressionsThrowCleanSyntaxErrors(string $expr): void
    {
        $diags = [];
        set_error_handler(function (int $errno, string $errstr) use (&$diags): bool {
            $diags[] = $errstr;

            return true;
        });

        try {
            try {
                (new Parser)->parse($expr);
                $this->fail("Expected SyntaxErrorException for: {$expr}");
            } catch (SyntaxErrorException $e) {
                $this->assertStringContainsString('Syntax error at character', $e->getMessage());
            }
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $diags, "PHP warnings/notices emitted while parsing: {$expr}");
    }

    /**
     * Return expressions with tokens that cannot follow what precedes them.
     *
     * @return list<array{string}>
     */
    public static function invalidLedTokenProvider(): array
    {
        return [
            ['avg([].size)+'],
            ['a = b'],
            ['a[?b = c]'],
            ['let $ = a in @'],
            ['@ `1`'],
            ['@``'],
            ['foo[]+'],
            ['foo#bar'],
            ['@ `"`'],
            ['+foo'],
            ['"foo'],
        ];
    }

    public function testParsesIdentifierFunctionName(): void
    {
        $parser = new Parser;

        $this->assertSame(
            [
                'type' => 'function',
                'value' => 'length',
                'children' => [
                    ['type' => 'current'],
                ],
            ],
            $parser->parse('length(@)')
        );
    }

    public function testParsesLetExpression(): void
    {
        $parser = new Parser;

        $this->assertSame(
            [
                'type' => 'let',
                'children' => [
                    [
                        'type' => 'bindings',
                        'children' => [
                            [
                                'type' => 'variable_binding',
                                'value' => 'a',
                                'children' => [
                                    ['type' => 'field', 'value' => 'foo'],
                                ],
                            ],
                            [
                                'type' => 'variable_binding',
                                'value' => 'b',
                                'children' => [
                                    ['type' => 'current'],
                                ],
                            ],
                        ],
                    ],
                    [
                        'type' => 'multi_select_list',
                        'children' => [
                            ['type' => 'variable', 'value' => 'a'],
                            ['type' => 'variable', 'value' => 'b'],
                        ],
                    ],
                ],
            ],
            $parser->parse('let $a = foo, $b = @ in [$a, $b]')
        );
    }

    public function testParsesSeparatedEntries(): void
    {
        $parser = new Parser;

        $this->assertCount(0, $parser->parse('length()')['children']);
        $this->assertCount(2, $parser->parse('contains(a, b)')['children']);
        $this->assertCount(2, $parser->parse('[a, b]')['children']);
        $this->assertCount(2, $parser->parse('{a: a, b: b}')['children']);
    }

    public function testNestsUpToTheDepthLimit(): void
    {
        $parser = new Parser(new Lexer, new ExpressionLimits(depth: 3));

        $this->assertSame(['type' => 'field', 'value' => 'a'], $parser->parse('((a))'));
        $this->assertSame(['type' => 'field', 'value' => 'a'], $parser->parse('((a))'));

        $this->expectException(InvalidExpressionException::class);

        $parser->parse('(((a)))');
    }

    #[DataProvider('deepNestingProvider')]
    public function testFailsDeepNestingWhileParsing(string $expression): void
    {
        $exception = null;

        try {
            (new Parser)->parse($expression);
        } catch (InvalidExpressionException $exception) {
        }

        $this->assertInstanceOf(InvalidExpressionException::class, $exception);
        $this->assertSame(['The :attribute expression may not nest more than [32] levels.'], $exception->messages());
    }

    /**
     * Return expressions nested far beyond the default depth within the default byte limit.
     *
     * @return iterable<string, array{string}>
     */
    public static function deepNestingProvider(): iterable
    {
        yield 'parentheses' => [str_repeat('(', 8000) . 'a' . str_repeat(')', 8000)];
        yield 'brackets' => [str_repeat('[', 8000) . 'a' . str_repeat(']', 8000)];
    }

    public function testCountsEveryConstructedNodeAgainstTheNodeLimit(): void
    {
        // a, b, the condition, the projection and its current node.
        $this->assertSame('projection', (new Parser(new Lexer, new ExpressionLimits(nodes: 5)))->parse('a[?b]')['type']);

        $exception = null;

        try {
            (new Parser(new Lexer, new ExpressionLimits(nodes: 4)))->parse('a[?b]');
        } catch (InvalidExpressionException $exception) {
        }

        $this->assertInstanceOf(InvalidExpressionException::class, $exception);
        $this->assertSame(['The :attribute expression may not contain more than [4] AST nodes.'], $exception->messages());
    }
}
