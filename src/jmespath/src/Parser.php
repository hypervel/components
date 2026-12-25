<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use BadMethodCallException;
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use Hypervel\JmesPath\Lexer as T;

use function array_filter;
use function array_map;
use function get_class_methods;
use function implode;
use function sprintf;
use function str_starts_with;
use function substr;

/**
 * JMESPath Pratt parser, bounded by the expression limits while it parses.
 *
 * @link https://dl.acm.org/doi/10.1145/512927.512931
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
 *
 * @phpstan-type AstNode array{type: string, value?: mixed, from?: string, children?: list<AstNode>}
 */
class Parser
{
    protected const array NULL_TOKEN = ['type' => T::T_EOF, 'value' => null];

    protected const array CURRENT_NODE = ['type' => T::T_CURRENT];

    /**
     * The binding power of each token type.
     */
    protected const array BINDING_POWER = [
        T::T_EOF => 0,
        T::T_QUOTED_IDENTIFIER => 0,
        T::T_IDENTIFIER => 0,
        T::T_VARIABLE => 0,
        T::T_ASSIGN => 0,
        T::T_UNKNOWN => 0,
        T::T_LITERAL => 0,
        T::T_RBRACKET => 0,
        T::T_RPAREN => 0,
        T::T_COMMA => 0,
        T::T_RBRACE => 0,
        T::T_NUMBER => 0,
        T::T_CURRENT => 0,
        T::T_EXPREF => 0,
        T::T_COLON => 0,
        T::T_PIPE => 1,
        T::T_OR => 2,
        T::T_AND => 3,
        T::T_COMPARATOR => 5,
        T::T_FLATTEN => 9,
        T::T_STAR => 20,
        T::T_FILTER => 21,
        T::T_DOT => 40,
        T::T_NOT => 45,
        T::T_LBRACE => 50,
        T::T_LBRACKET => 55,
        T::T_LPAREN => 60,
    ];

    /**
     * Acceptable tokens after a dot token.
     */
    protected const array AFTER_DOT = [
        T::T_IDENTIFIER => true, // foo.bar
        T::T_QUOTED_IDENTIFIER => true, // foo."bar"
        T::T_STAR => true, // foo.*
        T::T_LBRACE => true, // foo.{a: b}
        T::T_LBRACKET => true, // foo.[a, b]
        T::T_FILTER => true, // foo.[?bar==10]
    ];

    /** @var list<array{type: string, value: mixed, pos: int}> */
    protected array $tokens = [];

    /** @var array{type: string, value: mixed, pos?: int} */
    protected array $token = self::NULL_TOKEN;

    protected int $tpos = -1;

    protected string $expression = '';

    /**
     * The nodes constructed so far.
     */
    protected int $nodes = 0;

    /**
     * The current nesting of expressions.
     */
    protected int $depth = 0;

    /**
     * Create a parser bounded by the given limits.
     */
    public function __construct(
        protected Lexer $lexer = new Lexer,
        protected ExpressionLimits $limits = new ExpressionLimits,
    ) {
    }

    /**
     * Parse a JMESPath expression into an AST.
     *
     * @return AstNode
     *
     * @throws SyntaxErrorException
     * @throws InvalidExpressionException when the expression nests or grows beyond the limits
     */
    public function parse(string $expression): array
    {
        $this->expression = $expression;
        $this->tokens = $this->lexer->tokenize($expression);
        $this->tpos = -1;
        $this->nodes = 0;
        $this->depth = 0;
        $this->next();
        $result = $this->expr();

        if ($this->token['type'] === T::T_EOF) {
            return $result;
        }

        throw $this->syntax('Did not reach the end of the token stream');
    }

    /**
     * Parse an expression while rbp < lbp.
     *
     * @param int $rbp Right bound precedence
     * @return AstNode
     */
    protected function expr(int $rbp = 0): array
    {
        // Parentheses nest expressions without adding AST levels, so nesting is
        // bounded here, before recursion, as well as by the final AST depth.
        if (++$this->depth > $this->limits->depth) {
            throw new InvalidExpressionException([sprintf(
                'The :attribute expression may not nest more than [%d] levels.',
                $this->limits->depth,
            )]);
        }

        $left = $this->{"nud_{$this->token['type']}"}();

        while ($rbp < self::BINDING_POWER[$this->token['type']]) {
            $left = $this->{"led_{$this->token['type']}"}($left);
        }

        --$this->depth;

        return $left;
    }

    /**
     * Count a constructed node, failing once the expression has more than the limit allows.
     *
     * @param AstNode $node
     * @return AstNode
     */
    protected function node(array $node): array
    {
        if (++$this->nodes > $this->limits->nodes) {
            throw new InvalidExpressionException([sprintf(
                'The :attribute expression may not contain more than [%d] AST nodes.',
                $this->limits->nodes,
            )]);
        }

        return $node;
    }

    /**
     * Parse an identifier as a field.
     *
     * @return AstNode
     */
    protected function nud_identifier(): array
    {
        if ($this->isLet()) {
            return $this->parseLet();
        }

        $token = $this->token;
        $this->next();

        return $this->node(['type' => 'field', 'value' => $token['value']]);
    }

    /**
     * Recognize "let" as a keyword only when followed by a variable.
     */
    protected function isLet(): bool
    {
        return $this->token['type'] === T::T_IDENTIFIER
            && $this->token['value'] === 'let'
            && $this->lookahead() === T::T_VARIABLE;
    }

    /**
     * Parse the bindings and body of a let expression.
     *
     * @return AstNode
     */
    protected function parseLet(): array
    {
        $bindings = [];

        do {
            $this->next([T::T_VARIABLE => true]);
            $name = $this->token['value'];
            $this->next([T::T_ASSIGN => true]);
            $this->next();
            $bindings[] = $this->node([
                'type' => 'variable_binding',
                'value' => $name,
                'children' => [$this->expr()],
            ]);
        } while ($this->token['type'] === T::T_COMMA);

        if ($this->token['type'] !== T::T_IDENTIFIER || $this->token['value'] !== 'in') {
            throw $this->syntax('Expected "in" after the let bindings');
        }

        $this->next();

        return $this->node([
            'type' => 'let',
            'children' => [$this->node(['type' => 'bindings', 'children' => $bindings]), $this->expr()],
        ]);
    }

    /**
     * Parse a variable reference.
     *
     * @return AstNode
     */
    protected function nud_variable(): array
    {
        $name = $this->token['value'];
        $this->next();

        return $this->node(['type' => 'variable', 'value' => $name]);
    }

    /**
     * Parse a quoted identifier as a field, which cannot name a function.
     *
     * @return AstNode
     */
    protected function nud_quoted_identifier(): array
    {
        $token = $this->token;
        $this->next();
        $this->assertNotToken(T::T_LPAREN);

        return $this->node(['type' => 'field', 'value' => $token['value']]);
    }

    /**
     * Parse the current node, `@`.
     *
     * @return AstNode
     */
    protected function nud_current(): array
    {
        $this->next();

        return $this->node(self::CURRENT_NODE);
    }

    /**
     * Parse a JSON or raw string literal.
     *
     * @return AstNode
     */
    protected function nud_literal(): array
    {
        $token = $this->token;
        $this->next();

        return $this->node(['type' => 'literal', 'value' => $token['value']]);
    }

    /**
     * Parse an expression reference, `&expression`.
     *
     * @return AstNode
     */
    protected function nud_expref(): array
    {
        $this->next();

        return $this->node(['type' => T::T_EXPREF, 'children' => [$this->expr(self::BINDING_POWER[T::T_EXPREF])]]);
    }

    /**
     * Parse a negation, `!expression`.
     *
     * @return AstNode
     */
    protected function nud_not(): array
    {
        $this->next();

        return $this->node(['type' => T::T_NOT, 'children' => [$this->expr(self::BINDING_POWER[T::T_NOT])]]);
    }

    /**
     * Parse a parenthesized expression.
     *
     * @return AstNode
     */
    protected function nud_lparen(): array
    {
        $this->next();
        $result = $this->expr(0);

        if ($this->token['type'] !== T::T_RPAREN) {
            throw $this->syntax('Unclosed `(`');
        }

        $this->next();

        return $result;
    }

    /**
     * Parse a multi-select hash, `{key: expression, ...}`.
     *
     * @return AstNode
     */
    protected function nud_lbrace(): array
    {
        static $validKeys = [T::T_QUOTED_IDENTIFIER => true, T::T_IDENTIFIER => true];
        $this->next($validKeys);
        $pairs = [];

        do {
            $pairs[] = $this->parseKeyValuePair();

            if ($this->token['type'] === T::T_COMMA) {
                $this->next($validKeys);
            } elseif ($this->token['type'] !== T::T_RBRACE) {
                throw $this->syntax([T::T_COMMA => true, T::T_RBRACE => true]);
            }
        } while ($this->token['type'] !== T::T_RBRACE);

        $this->next();

        return $this->node(['type' => 'multi_select_hash', 'children' => $pairs]);
    }

    /**
     * Parse a flatten of the current node, `[]`.
     *
     * @return AstNode
     */
    protected function nud_flatten(): array
    {
        return $this->led_flatten($this->node(self::CURRENT_NODE));
    }

    /**
     * Parse a filter of the current node, `[?condition]`.
     *
     * @return AstNode
     */
    protected function nud_filter(): array
    {
        return $this->led_filter($this->node(self::CURRENT_NODE));
    }

    /**
     * Parse an object projection of the current node, `*`.
     *
     * @return AstNode
     */
    protected function nud_star(): array
    {
        return $this->parseWildcardObject($this->node(self::CURRENT_NODE));
    }

    /**
     * Parse the index, slice, array projection or multi-select list that starts an expression.
     *
     * @return AstNode
     */
    protected function nud_lbracket(): array
    {
        $this->next();
        $type = $this->token['type'];

        if ($type === T::T_NUMBER || $type === T::T_COLON) {
            return $this->parseArrayIndexExpression();
        }

        if ($type === T::T_STAR && $this->lookahead() === T::T_RBRACKET) {
            return $this->parseWildcardArray();
        }

        return $this->parseMultiSelectList();
    }

    /**
     * Parse the index, slice or array projection that follows an expression.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_lbracket(array $left): array
    {
        static $nextTypes = [T::T_NUMBER => true, T::T_COLON => true, T::T_STAR => true];
        $this->next($nextTypes);

        switch ($this->token['type']) {
            case T::T_NUMBER:
            case T::T_COLON:
                return $this->node([
                    'type' => 'subexpression',
                    'children' => [$left, $this->parseArrayIndexExpression()],
                ]);
            default:
                return $this->parseWildcardArray($left);
        }
    }

    /**
     * Parse a flatten of the left expression, `left[]`.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_flatten(array $left): array
    {
        $this->next();
        $flatten = $this->node(['type' => T::T_FLATTEN, 'children' => [$left]]);

        return $this->node([
            'type' => 'projection',
            'from' => 'array',
            'children' => [
                $flatten,
                $this->parseProjection(self::BINDING_POWER[T::T_FLATTEN]),
            ],
        ]);
    }

    /**
     * Parse the subexpression or object projection after a dot.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_dot(array $left): array
    {
        $this->next(self::AFTER_DOT);

        if ($this->token['type'] === T::T_STAR) {
            return $this->parseWildcardObject($left);
        }

        return $this->node([
            'type' => 'subexpression',
            'children' => [$left, $this->parseDot(self::BINDING_POWER[T::T_DOT])],
        ]);
    }

    /**
     * Parse an or-expression, `left || right`.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_or(array $left): array
    {
        $this->next();

        return $this->node([
            'type' => T::T_OR,
            'children' => [$left, $this->expr(self::BINDING_POWER[T::T_OR])],
        ]);
    }

    /**
     * Parse an and-expression, `left && right`.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_and(array $left): array
    {
        $this->next();

        return $this->node([
            'type' => T::T_AND,
            'children' => [$left, $this->expr(self::BINDING_POWER[T::T_AND])],
        ]);
    }

    /**
     * Parse a pipe, `left | right`.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_pipe(array $left): array
    {
        $this->next();

        return $this->node([
            'type' => T::T_PIPE,
            'children' => [$left, $this->expr(self::BINDING_POWER[T::T_PIPE])],
        ]);
    }

    /**
     * Parse a call of the function named by the left field.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_lparen(array $left): array
    {
        if ($left['type'] !== 'field' || $this->tokens[$this->tpos - 1]['type'] !== T::T_IDENTIFIER) {
            throw $this->syntax('Invalid function name');
        }

        $arguments = [];
        $this->next();

        while ($this->token['type'] !== T::T_RPAREN) {
            $arguments[] = $this->expr(0);

            if ($this->token['type'] === T::T_COMMA) {
                $this->next();
                $this->assertNotToken(T::T_RPAREN);
            } elseif ($this->token['type'] !== T::T_RPAREN) {
                throw $this->syntax([T::T_COMMA => true, T::T_RPAREN => true]);
            }
        }

        $this->next();

        // The function node replaces the field node that named it.
        return [
            'type' => 'function',
            // @phpstan-ignore offsetAccess.notFound (a field node holds its name)
            'value' => $left['value'],
            'children' => $arguments,
        ];
    }

    /**
     * Parse a filter of the left expression, `left[?condition]`.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_filter(array $left): array
    {
        $this->next();
        $expression = $this->expr();

        if ($this->token['type'] !== T::T_RBRACKET) {
            throw $this->syntax('Expected a closing rbracket for the filter');
        }

        $this->next();
        $rhs = $this->parseProjection(self::BINDING_POWER[T::T_FILTER]);
        $condition = $this->node(['type' => 'condition', 'children' => [$expression, $rhs]]);

        return $this->node([
            'type' => 'projection',
            'from' => 'array',
            'children' => [$left, $condition],
        ]);
    }

    /**
     * Parse a comparison, such as `left == right`.
     *
     * @param AstNode $left
     * @return AstNode
     */
    protected function led_comparator(array $left): array
    {
        $token = $this->token;
        $this->next();

        return $this->node([
            'type' => T::T_COMPARATOR,
            'value' => $token['value'],
            'children' => [$left, $this->expr(self::BINDING_POWER[T::T_COMPARATOR])],
        ]);
    }

    /**
     * Parse the right side of a projection, which is the current node when nothing follows it.
     *
     * @return AstNode
     */
    protected function parseProjection(int $bp): array
    {
        $type = $this->token['type'];

        if (self::BINDING_POWER[$type] < 10) {
            return $this->node(self::CURRENT_NODE);
        }

        if ($type === T::T_DOT) {
            $this->next(self::AFTER_DOT);

            return $this->parseDot($bp);
        }

        if ($type === T::T_LBRACKET || $type === T::T_FILTER) {
            return $this->expr($bp);
        }

        throw $this->syntax('Syntax error after projection');
    }

    /**
     * Parse the multi-select or expression after a dot.
     *
     * @return AstNode
     */
    protected function parseDot(int $bp): array
    {
        if ($this->token['type'] === T::T_LBRACKET) {
            $this->next();

            return $this->parseMultiSelectList();
        }

        if ($this->token['type'] === T::T_LBRACE) {
            // Like the multi-select list above, a multi-select hash ends any
            // projection: tokens that follow apply to the projected list.
            return $this->nud_lbrace();
        }

        if ($this->isLet()) {
            throw $this->syntax('A let expression is not allowed after a dot');
        }

        return $this->expr($bp);
    }

    /**
     * Parse one `key: expression` pair of a multi-select hash.
     *
     * @return AstNode
     */
    protected function parseKeyValuePair(): array
    {
        static $validColon = [T::T_COLON => true];
        $key = $this->token['value'];
        $this->next($validColon);
        $this->next();

        return $this->node([
            'type' => 'key_val_pair',
            'value' => $key,
            'children' => [$this->expr()],
        ]);
    }

    /**
     * Parse an object projection, `left.*`.
     *
     * @param null|AstNode $left
     * @return AstNode
     */
    protected function parseWildcardObject(?array $left = null): array
    {
        $this->next();

        return $this->node([
            'type' => 'projection',
            'from' => 'object',
            'children' => [
                $left ?? $this->node(self::CURRENT_NODE),
                $this->parseProjection(self::BINDING_POWER[T::T_STAR]),
            ],
        ]);
    }

    /**
     * Parse an array projection, `left[*]`.
     *
     * @param null|AstNode $left
     * @return AstNode
     */
    protected function parseWildcardArray(?array $left = null): array
    {
        static $getRbracket = [T::T_RBRACKET => true];
        $this->next($getRbracket);
        $this->next();

        return $this->node([
            'type' => 'projection',
            'from' => 'array',
            'children' => [
                $left ?? $this->node(self::CURRENT_NODE),
                $this->parseProjection(self::BINDING_POWER[T::T_STAR]),
            ],
        ]);
    }

    /**
     * Parse an array index expression (e.g., [0], [1:2:3]).
     *
     * @return AstNode
     */
    protected function parseArrayIndexExpression(): array
    {
        static $matchNext = [
            T::T_NUMBER => true,
            T::T_COLON => true,
            T::T_RBRACKET => true,
        ];

        $pos = 0;
        $parts = [null, null, null];
        $expected = $matchNext;

        do {
            if ($this->token['type'] === T::T_COLON) {
                if (++$pos > 2) {
                    throw $this->syntax('Invalid array slice syntax: too many colons');
                }
                $expected = $matchNext;
            } elseif ($this->token['type'] === T::T_NUMBER) {
                $parts[$pos] = $this->token['value'];
                $expected = [T::T_COLON => true, T::T_RBRACKET => true];
            }

            $this->next($expected);
        } while ($this->token['type'] !== T::T_RBRACKET);

        // Consume the closing bracket
        $this->next();

        if ($pos === 0) {
            // No colons were found so this is a simple index extraction
            return $this->node(['type' => 'index', 'value' => $parts[0]]);
        }

        // Sliced array from start (e.g., [2:])
        $slice = $this->node(['type' => 'slice', 'value' => $parts]);

        return $this->node([
            'type' => 'projection',
            'from' => 'array',
            'children' => [
                $slice,
                $this->parseProjection(self::BINDING_POWER[T::T_STAR]),
            ],
        ]);
    }

    /**
     * Parse a multi-select list, `[expression, ...]`.
     *
     * @return AstNode
     */
    protected function parseMultiSelectList(): array
    {
        $nodes = [];

        do {
            $nodes[] = $this->expr();

            if ($this->token['type'] === T::T_COMMA) {
                $this->next();
                $this->assertNotToken(T::T_RBRACKET);
            } elseif ($this->token['type'] !== T::T_RBRACKET) {
                throw $this->syntax([T::T_COMMA => true, T::T_RBRACKET => true]);
            }
        } while ($this->token['type'] !== T::T_RBRACKET);

        $this->next();

        return $this->node(['type' => 'multi_select_list', 'children' => $nodes]);
    }

    /**
     * Create a syntax error at the current token.
     *
     * @param array<string, true>|string $message
     */
    protected function syntax(array|string $message): SyntaxErrorException
    {
        return new SyntaxErrorException($message, $this->token, $this->expression);
    }

    /**
     * Return the type of the next token.
     */
    protected function lookahead(): string
    {
        return ! isset($this->tokens[$this->tpos + 1])
            ? T::T_EOF
            : $this->tokens[$this->tpos + 1]['type'];
    }

    /**
     * Advance to the next token, failing unless it is one of the given types.
     *
     * @param null|array<string, true> $match
     */
    protected function next(?array $match = null): void
    {
        if (! isset($this->tokens[$this->tpos + 1])) {
            $this->token = self::NULL_TOKEN;
        } else {
            $this->token = $this->tokens[++$this->tpos];
        }

        if ($match && ! isset($match[$this->token['type']])) {
            throw $this->syntax($match);
        }
    }

    /**
     * Fail when the current token has the given type.
     */
    protected function assertNotToken(string $type): void
    {
        if ($this->token['type'] === $type) {
            throw $this->syntax("Token {$this->tpos} not allowed to be {$type}");
        }
    }

    /**
     * Handle undefined tokens without paying the cost of validation.
     *
     * @param array<int, mixed> $arguments
     *
     * @internal
     */
    public function __call(string $method, array $arguments): mixed
    {
        $prefix = substr($method, 0, 4);

        if ($prefix === 'nud_' || $prefix === 'led_') {
            $token = substr($method, 4);
            $message = "Unexpected \"{$token}\" token ({$method}). Expected one of"
                . ' the following tokens: '
                . implode(', ', array_map(
                    static fn (string $name): string => '"' . substr($name, 4) . '"',
                    array_filter(
                        get_class_methods($this),
                        static fn (string $name): bool => str_starts_with($name, $prefix),
                    ),
                ));

            throw $this->syntax($message);
        }

        throw new BadMethodCallException("Call to undefined method {$method}");
    }
}
