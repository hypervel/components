<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Exceptions;

use Hypervel\JmesPath\Lexer;
use InvalidArgumentException;

use function array_keys;
use function array_map;
use function explode;
use function get_debug_type;
use function implode;
use function is_array;
use function is_bool;
use function is_object;
use function max;
use function mb_strlen;
use function mb_strwidth;
use function sprintf;
use function str_repeat;
use function strcspn;
use function strlen;
use function strrpos;
use function substr;

/**
 * Describes where and why an expression failed to parse.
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
class SyntaxErrorException extends InvalidArgumentException
{
    /**
     * Create an exception for the token where parsing failed.
     *
     * @param array<string, true>|string $expectedTypesOrMessage The token types that were expected, or a message
     * @param array{type: string, pos?: int, value?: mixed} $token
     */
    public function __construct(
        array|string $expectedTypesOrMessage,
        array $token,
        string $expression,
    ) {
        $token += ['pos' => strlen($expression), 'value' => null];
        // Token positions are byte offsets; the message reports characters.
        $prefix = substr($expression, 0, $token['pos']);
        $character = mb_strlen($prefix, 'UTF-8');
        $lf = strrpos($prefix, "\n");
        $cr = strrpos($prefix, "\r");
        $lineStart = max($lf === false ? 0 : $lf + 1, $cr === false ? 0 : $cr + 1);
        $line = substr($expression, $lineStart, strcspn($expression, "\r\n", $lineStart));
        $indent = implode("\t", array_map(
            static fn (string $span): string => str_repeat(' ', mb_strwidth($span, 'UTF-8')),
            explode("\t", substr($prefix, $lineStart)),
        ));
        $message = sprintf("Syntax error at character %d\n", $character)
            . $line . "\n" . $indent . "^\n";
        $message .= ! is_array($expectedTypesOrMessage)
            ? $expectedTypesOrMessage
            : $this->createTokenMessage($token, $expectedTypesOrMessage);

        parent::__construct($message);
    }

    /**
     * Describe the expected token types and the token found instead.
     *
     * @param array{type: string, pos: int, value: mixed} $token
     * @param array<string, true> $valid
     */
    protected function createTokenMessage(array $token, array $valid): string
    {
        return sprintf(
            'Expected one of the following: %s; found %s "%s"',
            implode(', ', array_keys($valid)),
            $token['type'],
            // Decoded literals need their JSON spelling or type; EOF's null value still means no token.
            match (true) {
                is_array($token['value']), is_object($token['value']) => get_debug_type($token['value']),
                is_bool($token['value']) => $token['value'] ? 'true' : 'false',
                $token['value'] === null && $token['type'] === Lexer::T_LITERAL => 'null',
                default => $token['value'],
            },
        );
    }
}
