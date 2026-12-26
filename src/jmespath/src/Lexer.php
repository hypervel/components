<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use function current;
use function in_array;
use function json_decode;
use function json_last_error;
use function key;
use function ltrim;
use function next;
use function str_replace;
use function str_split;
use function strcmp;
use function strlen;
use function substr;

/**
 * Tokenizes JMESPath expressions, decoding JSON literals in the expression's representation.
 *
 * Lexical scoping follows jmespath.php commit 8346b99d0670964111b5abddd5b6abc84576224c.
 *
 * Ported from mtdowling/jmespath.php 2.9.2 (https://github.com/jmespath/jmespath.php,
 * commit 2157c5e50e813ec6a96c1eed3be7f64a20fb32a8), which is distributed under the
 * following license:
 *
 * Copyright (c) 2014 Michael Dowling, https://github.com/mtdowling
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */
class Lexer
{
    public const string T_DOT = 'dot';

    public const string T_STAR = 'star';

    public const string T_COMMA = 'comma';

    public const string T_COLON = 'colon';

    public const string T_ASSIGN = 'assign';

    public const string T_VARIABLE = 'variable';

    public const string T_CURRENT = 'current';

    public const string T_EXPREF = 'expref';

    public const string T_LPAREN = 'lparen';

    public const string T_RPAREN = 'rparen';

    public const string T_LBRACE = 'lbrace';

    public const string T_RBRACE = 'rbrace';

    public const string T_LBRACKET = 'lbracket';

    public const string T_RBRACKET = 'rbracket';

    public const string T_FLATTEN = 'flatten';

    public const string T_IDENTIFIER = 'identifier';

    public const string T_NUMBER = 'number';

    public const string T_QUOTED_IDENTIFIER = 'quoted_identifier';

    public const string T_UNKNOWN = 'unknown';

    public const string T_PIPE = 'pipe';

    public const string T_OR = 'or';

    public const string T_AND = 'and';

    public const string T_NOT = 'not';

    public const string T_FILTER = 'filter';

    public const string T_LITERAL = 'literal';

    public const string T_EOF = 'eof';

    public const string T_COMPARATOR = 'comparator';

    public const int STATE_IDENTIFIER = 0;

    public const int STATE_NUMBER = 1;

    public const int STATE_SINGLE_CHAR = 2;

    public const int STATE_WHITESPACE = 3;

    public const int STATE_STRING_LITERAL = 4;

    public const int STATE_QUOTED_STRING = 5;

    public const int STATE_JSON_LITERAL = 6;

    public const int STATE_LBRACKET = 7;

    public const int STATE_PIPE = 8;

    public const int STATE_LT = 9;

    public const int STATE_GT = 10;

    public const int STATE_EQ = 11;

    public const int STATE_NOT = 12;

    public const int STATE_AND = 13;

    public const int STATE_VARIABLE = 14;

    /**
     * The token each character starts.
     */
    protected const array TRANSITION_TABLE = [
        '<' => self::STATE_LT,
        '>' => self::STATE_GT,
        '=' => self::STATE_EQ,
        '$' => self::STATE_VARIABLE,
        '!' => self::STATE_NOT,
        '[' => self::STATE_LBRACKET,
        '|' => self::STATE_PIPE,
        '&' => self::STATE_AND,
        '`' => self::STATE_JSON_LITERAL,
        '"' => self::STATE_QUOTED_STRING,
        "'" => self::STATE_STRING_LITERAL,
        '-' => self::STATE_NUMBER,
        '0' => self::STATE_NUMBER,
        '1' => self::STATE_NUMBER,
        '2' => self::STATE_NUMBER,
        '3' => self::STATE_NUMBER,
        '4' => self::STATE_NUMBER,
        '5' => self::STATE_NUMBER,
        '6' => self::STATE_NUMBER,
        '7' => self::STATE_NUMBER,
        '8' => self::STATE_NUMBER,
        '9' => self::STATE_NUMBER,
        ' ' => self::STATE_WHITESPACE,
        "\t" => self::STATE_WHITESPACE,
        "\n" => self::STATE_WHITESPACE,
        "\r" => self::STATE_WHITESPACE,
        '.' => self::STATE_SINGLE_CHAR,
        '*' => self::STATE_SINGLE_CHAR,
        ']' => self::STATE_SINGLE_CHAR,
        ',' => self::STATE_SINGLE_CHAR,
        ':' => self::STATE_SINGLE_CHAR,
        '@' => self::STATE_SINGLE_CHAR,
        '(' => self::STATE_SINGLE_CHAR,
        ')' => self::STATE_SINGLE_CHAR,
        '{' => self::STATE_SINGLE_CHAR,
        '}' => self::STATE_SINGLE_CHAR,
        '_' => self::STATE_IDENTIFIER,
        'A' => self::STATE_IDENTIFIER,
        'B' => self::STATE_IDENTIFIER,
        'C' => self::STATE_IDENTIFIER,
        'D' => self::STATE_IDENTIFIER,
        'E' => self::STATE_IDENTIFIER,
        'F' => self::STATE_IDENTIFIER,
        'G' => self::STATE_IDENTIFIER,
        'H' => self::STATE_IDENTIFIER,
        'I' => self::STATE_IDENTIFIER,
        'J' => self::STATE_IDENTIFIER,
        'K' => self::STATE_IDENTIFIER,
        'L' => self::STATE_IDENTIFIER,
        'M' => self::STATE_IDENTIFIER,
        'N' => self::STATE_IDENTIFIER,
        'O' => self::STATE_IDENTIFIER,
        'P' => self::STATE_IDENTIFIER,
        'Q' => self::STATE_IDENTIFIER,
        'R' => self::STATE_IDENTIFIER,
        'S' => self::STATE_IDENTIFIER,
        'T' => self::STATE_IDENTIFIER,
        'U' => self::STATE_IDENTIFIER,
        'V' => self::STATE_IDENTIFIER,
        'W' => self::STATE_IDENTIFIER,
        'X' => self::STATE_IDENTIFIER,
        'Y' => self::STATE_IDENTIFIER,
        'Z' => self::STATE_IDENTIFIER,
        'a' => self::STATE_IDENTIFIER,
        'b' => self::STATE_IDENTIFIER,
        'c' => self::STATE_IDENTIFIER,
        'd' => self::STATE_IDENTIFIER,
        'e' => self::STATE_IDENTIFIER,
        'f' => self::STATE_IDENTIFIER,
        'g' => self::STATE_IDENTIFIER,
        'h' => self::STATE_IDENTIFIER,
        'i' => self::STATE_IDENTIFIER,
        'j' => self::STATE_IDENTIFIER,
        'k' => self::STATE_IDENTIFIER,
        'l' => self::STATE_IDENTIFIER,
        'm' => self::STATE_IDENTIFIER,
        'n' => self::STATE_IDENTIFIER,
        'o' => self::STATE_IDENTIFIER,
        'p' => self::STATE_IDENTIFIER,
        'q' => self::STATE_IDENTIFIER,
        'r' => self::STATE_IDENTIFIER,
        's' => self::STATE_IDENTIFIER,
        't' => self::STATE_IDENTIFIER,
        'u' => self::STATE_IDENTIFIER,
        'v' => self::STATE_IDENTIFIER,
        'w' => self::STATE_IDENTIFIER,
        'x' => self::STATE_IDENTIFIER,
        'y' => self::STATE_IDENTIFIER,
        'z' => self::STATE_IDENTIFIER,
    ];

    /**
     * Valid identifier characters after the first character.
     */
    protected const array VALID_IDENTIFIER = [
        'A' => true, 'B' => true, 'C' => true, 'D' => true, 'E' => true,
        'F' => true, 'G' => true, 'H' => true, 'I' => true, 'J' => true,
        'K' => true, 'L' => true, 'M' => true, 'N' => true, 'O' => true,
        'P' => true, 'Q' => true, 'R' => true, 'S' => true, 'T' => true,
        'U' => true, 'V' => true, 'W' => true, 'X' => true, 'Y' => true,
        'Z' => true, 'a' => true, 'b' => true, 'c' => true, 'd' => true,
        'e' => true, 'f' => true, 'g' => true, 'h' => true, 'i' => true,
        'j' => true, 'k' => true, 'l' => true, 'm' => true, 'n' => true,
        'o' => true, 'p' => true, 'q' => true, 'r' => true, 's' => true,
        't' => true, 'u' => true, 'v' => true, 'w' => true, 'x' => true,
        'y' => true, 'z' => true, '_' => true, '0' => true, '1' => true,
        '2' => true, '3' => true, '4' => true, '5' => true, '6' => true,
        '7' => true, '8' => true, '9' => true,
    ];

    /**
     * Valid number characters after the first character.
     */
    protected const array NUMBERS = [
        '0' => true, '1' => true, '2' => true, '3' => true, '4' => true,
        '5' => true, '6' => true, '7' => true, '8' => true, '9' => true,
    ];

    /**
     * The token type of each single-character token.
     */
    protected const array SIMPLE_TOKENS = [
        '.' => self::T_DOT,
        '*' => self::T_STAR,
        ']' => self::T_RBRACKET,
        ',' => self::T_COMMA,
        ':' => self::T_COLON,
        '@' => self::T_CURRENT,
        '(' => self::T_LPAREN,
        ')' => self::T_RPAREN,
        '{' => self::T_LBRACE,
        '}' => self::T_RBRACE,
    ];

    /**
     * Create a lexer.
     *
     * @param bool $associative Whether JSON literals decode objects as PHP arrays rather than stdClass objects
     */
    public function __construct(
        protected bool $associative = false,
    ) {
    }

    /**
     * Tokenize the JMESPath expression into an array of tokens hashes that
     * contain a 'type', 'value', and 'pos' (a byte offset).
     *
     * @return list<array{type: string, value: mixed, pos: int}>
     */
    public function tokenize(string $input): array
    {
        $tokens = [];

        if ($input === '') {
            goto eof;
        }

        $chars = str_split($input);

        while (false !== ($current = current($chars))) {
            // Every character must be in the transition character table.
            if (! isset(self::TRANSITION_TABLE[$current])) {
                $tokens[] = [
                    'type' => self::T_UNKNOWN,
                    'pos' => key($chars),
                    'value' => $current,
                ];
                next($chars);

                continue;
            }

            $state = self::TRANSITION_TABLE[$current];

            if ($state === self::STATE_SINGLE_CHAR) {
                // Consume simple tokens like ".", ",", "@", etc.
                $tokens[] = [
                    // @phpstan-ignore offsetAccess.notFound (every single-character state has a simple token)
                    'type' => self::SIMPLE_TOKENS[$current],
                    'pos' => key($chars),
                    'value' => $current,
                ];
                next($chars);
            } elseif ($state === self::STATE_IDENTIFIER || $state === self::STATE_VARIABLE) {
                $start = key($chars);
                if ($state === self::STATE_VARIABLE) {
                    $current = next($chars);
                    if ($current === false || (self::TRANSITION_TABLE[$current] ?? null) !== self::STATE_IDENTIFIER) {
                        $tokens[] = ['type' => self::T_UNKNOWN, 'value' => '$', 'pos' => $start];

                        continue;
                    }
                }

                $buffer = '';
                do {
                    $buffer .= $current;
                    $current = next($chars);
                } while ($current !== false && isset(self::VALID_IDENTIFIER[$current]));
                $tokens[] = [
                    'type' => $state === self::STATE_VARIABLE ? self::T_VARIABLE : self::T_IDENTIFIER,
                    'value' => $buffer,
                    'pos' => $start,
                ];
            } elseif ($state === self::STATE_WHITESPACE) {
                // Skip whitespace
                next($chars);
            } elseif ($state === self::STATE_LBRACKET) {
                // Consume "[", "[?", and "[]"
                $position = key($chars);
                $actual = next($chars);
                if ($actual === ']') {
                    next($chars);
                    $tokens[] = [
                        'type' => self::T_FLATTEN,
                        'pos' => $position,
                        'value' => '[]',
                    ];
                } elseif ($actual === '?') {
                    next($chars);
                    $tokens[] = [
                        'type' => self::T_FILTER,
                        'pos' => $position,
                        'value' => '[?',
                    ];
                } else {
                    $tokens[] = [
                        'type' => self::T_LBRACKET,
                        'pos' => $position,
                        'value' => '[',
                    ];
                }
            } elseif ($state === self::STATE_STRING_LITERAL) {
                // Consume raw string literals
                $t = $this->inside($chars, "'", self::T_LITERAL);
                $t['value'] = str_replace("\\'", "'", $t['value']);
                $tokens[] = $t;
            } elseif ($state === self::STATE_PIPE) {
                // Consume pipe and OR
                $tokens[] = $this->matchOr($chars, '|', '|', self::T_OR, self::T_PIPE);
            } elseif ($state === self::STATE_JSON_LITERAL) {
                // Consume JSON literals
                $token = $this->inside($chars, '`', self::T_LITERAL);
                if ($token['type'] === self::T_LITERAL) {
                    $token['value'] = str_replace('\`', '`', $token['value']);
                    $token = $this->parseJson($token);
                }
                $tokens[] = $token;
            } elseif ($state === self::STATE_NUMBER) {
                // Consume numbers
                $start = key($chars);
                $buffer = '';
                do {
                    $buffer .= $current;
                    $current = next($chars);
                } while ($current !== false && isset(self::NUMBERS[$current]));
                $value = $this->parseIndexNumber($buffer);
                $tokens[] = [
                    'type' => $value === null ? self::T_UNKNOWN : self::T_NUMBER,
                    'value' => $value === null ? $buffer : $value,
                    'pos' => $start,
                ];
            } elseif ($state === self::STATE_QUOTED_STRING) {
                // Consume quoted identifiers
                $token = $this->inside($chars, '"', self::T_QUOTED_IDENTIFIER);
                if ($token['type'] === self::T_QUOTED_IDENTIFIER) {
                    $token['value'] = '"' . $token['value'] . '"';
                    $token = $this->parseJson($token);
                }
                $tokens[] = $token;
            } elseif ($state === self::STATE_EQ) {
                // Consume equals
                $tokens[] = $this->matchOr($chars, '=', '=', self::T_COMPARATOR, self::T_ASSIGN);
            } elseif ($state === self::STATE_AND) {
                $tokens[] = $this->matchOr($chars, '&', '&', self::T_AND, self::T_EXPREF);
            } elseif ($state === self::STATE_NOT) {
                // Consume not equal
                $tokens[] = $this->matchOr($chars, '!', '=', self::T_COMPARATOR, self::T_NOT);
            } else {
                // either '<' or '>'
                // Consume less than and greater than
                $tokens[] = $this->matchOr($chars, $current, '=', self::T_COMPARATOR, self::T_COMPARATOR);
            }
        }

        eof:
        $tokens[] = [
            'type' => self::T_EOF,
            'pos' => strlen($input),
            'value' => null,
        ];

        // @phpstan-ignore return.type (a position is read only while a character is current)
        return $tokens;
    }

    /**
     * Return a token based on whether or not the next token matches the
     * expected value. If it does, a token of "$type" is returned. Otherwise,
     * a token of "$orElse" type is returned.
     *
     * @param array<int, string> $chars Array of characters by reference
     * @param string $type Expected result type
     * @param string $orElse Otherwise return a token of this type
     * @return array{type: string, value: string, pos: int}
     */
    protected function matchOr(array &$chars, string $current, string $expected, string $type, string $orElse): array
    {
        $position = key($chars);

        if (next($chars) === $expected) {
            next($chars);
            // @phpstan-ignore return.type (a position is read only while a character is current)
            return [
                'type' => $type,
                'pos' => $position,
                'value' => $current . $expected,
            ];
        }

        // @phpstan-ignore return.type (a position is read only while a character is current)
        return [
            'type' => $orElse,
            'pos' => $position,
            'value' => $current,
        ];
    }

    /**
     * Return a token that is the result of consuming inside of delimiter
     * characters. Escaped delimiters will be adjusted before returning a
     * value. If the token is not closed, "unknown" is returned.
     *
     * @param array<int, string> $chars Array of characters by reference
     * @return array{type: string, value: string, pos: int}
     */
    protected function inside(array &$chars, string $delimiter, string $type): array
    {
        $position = key($chars);
        $current = next($chars);
        $buffer = '';

        while ($current !== $delimiter) {
            if ($current === '\\') {
                $buffer .= '\\';
                $current = next($chars);
            }
            if ($current === false) {
                // Unclosed delimiter
                // @phpstan-ignore return.type (a position is read only while a character is current)
                return [
                    'type' => self::T_UNKNOWN,
                    'value' => $buffer,
                    'pos' => $position,
                ];
            }
            $buffer .= $current;
            $current = next($chars);
        }

        next($chars);

        // @phpstan-ignore return.type (a position is read only while a character is current)
        return ['type' => $type, 'value' => $buffer, 'pos' => $position];
    }

    /**
     * Parse a bare index/slice integer token ("-"? digit+). Return null
     * when the buffer is a lone "-" or the value cannot be represented as a
     * PHP integer.
     */
    protected function parseIndexNumber(string $buffer): ?int
    {
        if ($buffer === '-') {
            return null;
        }

        $negative = $buffer[0] === '-';
        $digits = ltrim($negative ? substr($buffer, 1) : $buffer, '0') ?: '0';
        $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)
        ) {
            return null;
        }

        return (int) $buffer;
    }

    /**
     * Parse a JSON token in the lexer's representation, or set the token type to "unknown" on error.
     *
     * @param array{type: string, value: string, pos: int} $token
     * @return array{type: string, value: mixed, pos: int}
     */
    protected function parseJson(array $token): array
    {
        $value = json_decode($token['value'], $this->associative);

        if (in_array(json_last_error(), [JSON_ERROR_SYNTAX, JSON_ERROR_STATE_MISMATCH], true)) {
            // Legacy support for elided quotes. Try to parse again by adding
            // quotes around the bad input value.
            $value = json_decode('"' . $token['value'] . '"', true);
        }

        if (json_last_error() !== JSON_ERROR_NONE) {
            $token['type'] = self::T_UNKNOWN;

            return $token;
        }

        $token['value'] = $value;

        return $token;
    }
}
