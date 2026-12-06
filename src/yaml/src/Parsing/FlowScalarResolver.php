<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;

use function hexdec;
use function mb_chr;
use function min;
use function ord;
use function rtrim;
use function str_repeat;
use function str_replace;
use function strcspn;
use function strlen;
use function strspn;
use function substr;
use function substr_compare;

class FlowScalarResolver
{
    private const array ESCAPES = [
        '0' => "\0",
        'a' => "\x07",
        'b' => "\x08",
        'e' => "\x1b",
        'f' => "\x0c",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'v' => "\x0b",
        'N' => "\u{0085}",
        '_' => "\u{00a0}",
        'L' => "\u{2028}",
        'P' => "\u{2029}",
        ' ' => ' ',
        '"' => '"',
        '/' => '/',
        '\\' => '\\',
        "\t" => "\t",
    ];

    /**
     * Resolve plain or quoted text without applying a schema.
     *
     * @param null|Closure(Diagnostic): void $onError
     * @return array{value: string, style: ?ScalarStyle, comment: string, range: array{int, int, int}}
     */
    public static function resolve(FlowScalar $scalar, bool $strict = true, ?Closure $onError = null): array
    {
        $source = $scalar->source;
        $length = strlen($source);
        $valueEnd = $scalar->offset + $length;
        $style = match ($scalar->type) {
            TokenType::Scalar => ScalarStyle::Plain,
            TokenType::SingleQuotedScalar => ScalarStyle::SingleQuoted,
            TokenType::DoubleQuotedScalar => ScalarStyle::DoubleQuoted,
            default => null,
        };

        if ($style === null) {
            self::report($onError, 'UNEXPECTED_TOKEN', "Expected a flow scalar, but found {$scalar->type->value}.", $scalar->offset, $valueEnd);

            return ['value' => '', 'style' => null, 'comment' => '', 'range' => [$scalar->offset, $valueEnd, $valueEnd]];
        }

        Input::validateCharacters($source, $scalar->offset, $style !== ScalarStyle::Plain, $onError);

        if ($style === ScalarStyle::Plain) {
            $start = $source[0] ?? '';
            $description = match ($start) {
                "\t" => 'a tab character',
                ',' => 'flow indicator character ,',
                '%' => 'directive indicator character %',
                '|', '>' => "block scalar indicator {$start}",
                '@', '`' => "reserved character {$start}",
                default => null,
            };

            if ($description !== null) {
                self::report($onError, 'BAD_SCALAR_START', "Plain values cannot start with {$description}.", $scalar->offset, $scalar->offset + 1);
            }

            $value = self::foldLines($source, 0, $length);
        } else {
            $closed = self::isClosed($source, $style);
            $bodyEnd = $closed ? $length - 1 : $length;
            $value = $style === ScalarStyle::SingleQuoted
                ? str_replace("''", "'", self::foldLines($source, 1, $bodyEnd))
                : self::doubleQuoted($source, $bodyEnd, $scalar->offset, $onError);

            if (! $closed) {
                $quote = $style === ScalarStyle::SingleQuoted ? "'" : '"';
                self::report($onError, 'MISSING_CHAR', "Missing closing {$quote} quote.", $valueEnd, $valueEnd);
            }
        }

        $end = EndResolver::resolve($scalar->end, $valueEnd, $strict, $onError);

        return ['value' => $value, 'style' => $style, 'comment' => $end['comment'], 'range' => [$scalar->offset, $valueEnd, $end['offset']]];
    }

    /**
     * Distinguish a closing delimiter from an escaped terminal quote.
     */
    private static function isClosed(string $source, ScalarStyle $style): bool
    {
        $length = strlen($source);

        if ($length < 2) {
            return false;
        }

        if ($style === ScalarStyle::SingleQuoted) {
            $position = $length - 1;

            while ($position > 0 && $source[$position] === "'") {
                --$position;
            }

            return ($length - 1 - $position) % 2 === 1;
        }

        if ($source[$length - 1] !== '"') {
            return false;
        }

        $position = $length - 2;

        while ($position > 0 && $source[$position] === '\\') {
            --$position;
        }

        return ($length - 2 - $position) % 2 === 0;
    }

    /**
     * Fold physical lines while preserving whitespace inside the first and last lines.
     */
    private static function foldLines(string $source, int $position, int $end): string
    {
        $value = '';

        while ($position < $end) {
            $lineEnd = $position + strcspn($source, "\r\n", $position, $end - $position);
            $contentEnd = $lineEnd;

            if ($lineEnd < $end) {
                while ($contentEnd > $position && ($source[$contentEnd - 1] === ' ' || $source[$contentEnd - 1] === "\t")) {
                    --$contentEnd;
                }
            }

            $value .= substr($source, $position, $contentEnd - $position);
            $position = $lineEnd;

            if ($position < $end) {
                $value .= self::foldBreaks($source, $position, $end);
            }
        }

        return $value;
    }

    /**
     * Decode double-quoted text within its actual content boundary.
     *
     * @param null|Closure(Diagnostic): void $onError
     */
    private static function doubleQuoted(string $source, int $end, int $offset, ?Closure $onError): string
    {
        $value = '';

        for ($position = 1; $position < $end;) {
            $length = strcspn($source, "\\\r\n", $position, $end - $position);

            if ($length > 0) {
                $text = substr($source, $position, $length);
                $position += $length;
                // Trim only source whitespace, leaving previously decoded escapes intact.
                $value .= $position < $end && ($source[$position] === "\r" || $source[$position] === "\n")
                    ? rtrim($text, " \t") : $text;

                continue;
            }

            if ($source[$position] === '\\') {
                $value .= self::escape($source, $position, $end, $offset, $onError);
            } else {
                $value .= self::foldBreaks($source, $position, $end);
            }
        }

        return $value;
    }

    /**
     * Consume a physical break run and its non-content horizontal whitespace.
     */
    private static function foldBreaks(string $source, int &$position, int $end, bool $escaped = false): string
    {
        $count = 0;

        do {
            $position += $source[$position] === "\r" && $position + 1 < $end && $source[$position + 1] === "\n" ? 2 : 1;
            $position += strspn($source, " \t", $position, $end - $position);
            ++$count;
        } while ($position < $end && ($source[$position] === "\r" || $source[$position] === "\n"));

        return ! $escaped && $count === 1 ? ' ' : str_repeat("\n", $count - 1);
    }

    /**
     * Decode an escape or retain its raw spelling when reporting an error.
     *
     * @param null|Closure(Diagnostic): void $onError
     */
    private static function escape(string $source, int &$position, int $end, int $offset, ?Closure $onError): string
    {
        $start = $position++;
        $character = $position < $end ? $source[$position] : '';

        if (isset(self::ESCAPES[$character])) {
            ++$position;

            return self::ESCAPES[$character];
        }

        if ($character === "\r" || $character === "\n") {
            return self::foldBreaks($source, $position, $end, escaped: true);
        }

        if ($character === 'x' || $character === 'u' || $character === 'U') {
            $length = match ($character) {
                'x' => 2,
                'u' => 4,
                'U' => 8,
            };
            ++$position;
            $digitStart = $position;
            $position = min($end, $position + $length);
            $valid = $position - $digitStart === $length && strspn($source, '0123456789abcdefABCDEF', $digitStart, $length) === $length;

            if ($valid) {
                $code = hexdec(substr($source, $digitStart, $length));

                if ($character === 'u' && $code >= 0xD800 && $code <= 0xDBFF
                    && $position + 6 <= $end && substr_compare($source, '\u', $position, 2) === 0
                    && strspn($source, '0123456789abcdefABCDEF', $position + 2, 4) === 4) {
                    $low = hexdec(substr($source, $position + 2, 4));

                    if ($low >= 0xDC00 && $low <= 0xDFFF) {
                        $position += 6;
                        $code = 0x10000 + ($code - 0xD800) * 0x400 + $low - 0xDC00;
                    }
                }

                if ($code <= 0x10FFFF && ($code < 0xD800 || $code > 0xDFFF)) {
                    return mb_chr((int) $code, 'UTF-8');
                }
            }
        } elseif ($position < $end) {
            ++$position;
        }

        // Invalid escape payloads may contain UTF-8; keep diagnostic ends on a character boundary.
        while ($position < $end && (ord($source[$position]) & 0xC0) === 0x80) {
            ++$position;
        }

        $raw = substr($source, $start, $position - $start);
        self::report($onError, 'BAD_DQ_ESCAPE', "Invalid escape sequence {$raw}", $offset + $start, $offset + $position);

        return $raw;
    }

    /**
     * Report a recoverable scalar error or throw when no handler is supplied.
     *
     * @param null|Closure(Diagnostic): void $onError
     */
    private static function report(?Closure $onError, string $code, string $message, int $start, int $end): void
    {
        $diagnostic = new Diagnostic($code, $message, [$start, $end]);

        if ($onError === null) {
            throw new ParseException($diagnostic);
        }

        $onError($diagnostic);
    }
}
