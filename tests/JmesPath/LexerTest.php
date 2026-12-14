<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Lexer;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_column;
use function str_repeat;

class LexerTest extends TestCase
{
    #[DataProvider('inputProvider')]
    public function testTokenizesInput(string $input, string $type): void
    {
        $l = new Lexer;
        $tokens = $l->tokenize($input);
        $this->assertSame([$type, Lexer::T_EOF], array_column($tokens, 'type'));
    }

    /**
     * Return single tokens and their types.
     *
     * @return list<array{string, string}>
     */
    public static function inputProvider(): array
    {
        return [
            ['0', 'number'],
            ['1', 'number'],
            ['2', 'number'],
            ['3', 'number'],
            ['4', 'number'],
            ['5', 'number'],
            ['6', 'number'],
            ['7', 'number'],
            ['8', 'number'],
            ['9', 'number'],
            ['-1', 'number'],
            ['.', 'dot'],
            ['{', 'lbrace'],
            ['}', 'rbrace'],
            ['[', 'lbracket'],
            [']', 'rbracket'],
            [':', 'colon'],
            [',', 'comma'],
            ['||', 'or'],
            ['*', 'star'],
            ['foo', 'identifier'],
            ['=', 'assign'],
            ['==', 'comparator'],
            ['$foo', 'variable'],
            ['$_', 'variable'],
            ['$', 'unknown'],
            ['"foo"', 'quoted_identifier'],
            ['`true`', 'literal'],
            ['`false`', 'literal'],
            ['`null`', 'literal'],
            ['`"true"`', 'literal'],
        ];
    }

    public function testTokenizesBareDecimalsAndMalformedVariables(): void
    {
        $lexer = new Lexer;
        foreach (['-1.5', '109.5'] as $input) {
            $this->assertSame(['number', 'dot', 'number', 'eof'], array_column($lexer->tokenize($input), 'type'));
        }
        $this->assertSame(['unknown', 'number', 'eof'], array_column($lexer->tokenize('$1'), 'type'));
        $this->assertSame(['unknown', 'identifier', 'eof'], array_column($lexer->tokenize('$ foo'), 'type'));
    }

    public function testRejectsOverlyNestedJsonLiteralsAndKeepsElidedQuotes(): void
    {
        $lexer = new Lexer;
        $source = '`' . str_repeat('[', 513) . '0' . str_repeat(']', 513) . '`';
        $this->assertSame('unknown', $lexer->tokenize($source)[0]['type']);
        $this->assertSame('[}', $lexer->tokenize('`[}`')[0]['value']);
    }

    public function testTokenizesJsonLiterals(): void
    {
        $l = new Lexer;
        $tokens = $l->tokenize('`null`, `false`, `true`, `"abc"`, `"ab\"c"`,'
            . '`0`, `0.45`, `-0.5`');
        $this->assertNull($tokens[0]['value']);
        $this->assertFalse($tokens[2]['value']);
        $this->assertTrue($tokens[4]['value']);
        $this->assertEquals('abc', $tokens[6]['value']);
        $this->assertEquals('ab"c', $tokens[8]['value']);
        $this->assertSame(0, $tokens[10]['value']);
        $this->assertSame(0.45, $tokens[12]['value']);
        $this->assertSame(-0.5, $tokens[14]['value']);
    }

    public function testTokenizesJsonNumbers(): void
    {
        $l = new Lexer;
        $tokens = $l->tokenize('`10`, `1.2`, `-10.20e-10`, `1.2E+2`');
        $this->assertEquals(10, $tokens[0]['value']);
        $this->assertEquals(1.2, $tokens[2]['value']);
        $this->assertEquals(-1.02E-9, $tokens[4]['value']);
        $this->assertEquals(120, $tokens[6]['value']);
    }

    public function testTokenizesVariables(): void
    {
        $l = new Lexer;
        $tokens = $l->tokenize('let $foo_1 = $Bar');
        $this->assertSame('identifier', $tokens[0]['type']);
        $this->assertSame('variable', $tokens[1]['type']);
        $this->assertSame('foo_1', $tokens[1]['value']);
        $this->assertSame(4, $tokens[1]['pos']);
        $this->assertSame('assign', $tokens[2]['type']);
        $this->assertSame('variable', $tokens[3]['type']);
        $this->assertSame('Bar', $tokens[3]['value']);
        $this->assertSame(13, $tokens[3]['pos']);
    }

    public function testDecodesJsonObjectLiteralsPerRepresentation(): void
    {
        $this->assertEquals((object) ['a' => [new stdClass]], (new Lexer)->tokenize('`{"a": [{}]}`')[0]['value']);
        $this->assertSame(['a' => [[]]], (new Lexer(associative: true))->tokenize('`{"a": [{}]}`')[0]['value']);
    }

    #[DataProvider('operatorPositionProvider')]
    public function testPositionsOperatorsAtTheirFirstByte(string $input, int $index, string $type, int $position): void
    {
        $token = (new Lexer)->tokenize($input)[$index];

        $this->assertSame($type, $token['type']);
        $this->assertSame($position, $token['pos']);
    }

    /**
     * Return expressions, a token index, and that token's type and byte offset.
     *
     * @return iterable<string, array{string, int, string, int}>
     */
    public static function operatorPositionProvider(): iterable
    {
        yield 'single operator at the end' => ['foo =', 1, 'assign', 4];
        yield 'double operator at the end' => ['a ==', 1, 'comparator', 2];
        yield 'double operator inside' => ['a==b', 1, 'comparator', 1];
        yield 'or' => ['a||b', 1, 'or', 1];
        yield 'and' => ['a && b', 1, 'and', 2];
        yield 'not at the end' => ['a !', 1, 'not', 2];
        yield 'less than or equal' => ['a<=b', 1, 'comparator', 1];
        yield 'after multibyte text' => ["\"\u{00E9}\",", 1, 'comma', 4];
        yield 'end after multibyte text' => ["\"\u{00E9}\",", 2, 'eof', 5];
    }

    public function testCanWorkWithElidedJsonLiterals(): void
    {
        $l = new Lexer;
        $tokens = $l->tokenize('`foo`');
        $this->assertEquals('foo', $tokens[0]['value']);
        $this->assertEquals('literal', $tokens[0]['type']);
    }

    public function testHugeIndexLiteralIsUnknownInsteadOfClamped(): void
    {
        $lexer = new Lexer;
        $tokens = $lexer->tokenize('foo[999999999999999999999999999999999999999]');

        $this->assertSame('identifier', $tokens[0]['type']);
        $this->assertSame('lbracket', $tokens[1]['type']);
        $this->assertSame('unknown', $tokens[2]['type']);
    }

    public function testBareMinusIndexIsUnknown(): void
    {
        $lexer = new Lexer;
        $tokens = $lexer->tokenize('foo[-]');

        $this->assertSame('unknown', $tokens[2]['type']);
    }

    public function testIndexIntegerBoundariesAndLeadingZeros(): void
    {
        $lexer = new Lexer;

        $tokens = $lexer->tokenize('foo[' . PHP_INT_MAX . ']');
        $this->assertSame(PHP_INT_MAX, $tokens[2]['value']);

        $tokens = $lexer->tokenize('foo[' . PHP_INT_MIN . ']');
        $this->assertSame(PHP_INT_MIN, $tokens[2]['value']);

        $tokens = $lexer->tokenize('foo[' . PHP_INT_MAX . '0]');
        $this->assertSame('unknown', $tokens[2]['type']);

        $tokens = $lexer->tokenize('foo[' . PHP_INT_MIN . '0]');
        $this->assertSame('unknown', $tokens[2]['type']);

        $tokens = $lexer->tokenize('foo[0000000000000000000000007]');
        $this->assertSame(7, $tokens[2]['value']);

        $tokens = $lexer->tokenize('foo[-0]');
        $this->assertSame(0, $tokens[2]['value']);
    }
}
