<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Serialization;

use Hypervel\Yaml\Enums\BlockStyle;
use Hypervel\Yaml\Enums\FoldMode;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Options\DumpOptions;
use RuntimeException;

use function json_encode;
use function mb_check_encoding;
use function mb_ord;
use function ord;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function strspn;
use function substr;
use function substr_compare;

class StringFormatter
{
    /**
     * Format comment lines while retaining intentional blank lines.
     */
    public static function comment(string $value, DumpOptions $options): string
    {
        if ($options->commentFormatter !== null) {
            return ($options->commentFormatter)($value);
        }

        return preg_replace('/^(?!$)(?: $)?/m', '#', str_replace(["\r\n", "\r"], "\n", $value))
            ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Emit a string using a preferred style without changing its decoded value.
     */
    public static function format(
        string $value,
        StringifyContext $context,
        ?ScalarStyle $style = null,
        ?string $comment = null,
    ): string {
        $context->commentConsumed = $context->chompKeep = false;

        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new DumpException('YAML text must be valid UTF-8; use a binary scalar for arbitrary bytes.');
        }

        $selected = $style ?? ($context->implicitKey ? $context->options->defaultKeyStyle : null)
            ?? $context->options->defaultStringStyle;

        if (preg_match('/[\x00-\x08\x0b-\x1f\x7f-\x9f\x{feff}\x{fffe}\x{ffff}]/u', $value) === 1) {
            $selected = ScalarStyle::DoubleQuoted;
        }

        return match ($selected) {
            ScalarStyle::DoubleQuoted => self::doubleQuoted($value, $context),
            ScalarStyle::SingleQuoted => self::singleQuoted($value, $context),
            ScalarStyle::Literal, ScalarStyle::Folded => $context->implicitKey || $context->inFlow
                ? self::quoted($value, $context)
                : self::block($value, $context, $selected, $comment),
            ScalarStyle::Plain => self::plain($value, $context, $style, $comment),
        };
    }

    /**
     * Escape quoted text, preserving whitespace around physical line breaks.
     */
    private static function doubleQuoted(string $value, StringifyContext $context): string
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($context->options->doubleQuotedAsJson) {
            return $json;
        }

        $json = preg_replace_callback('/[\x7f-\x9f\x{feff}\x{fffe}\x{ffff}]/u', static function (array $match): string {
            $code = mb_ord($match[0], 'UTF-8');

            return $code === 0x85 ? '\N' : sprintf($code <= 0xFF ? '\x%02x' : '\u%04x', $code);
        }, $json) ?? throw new RuntimeException(preg_last_error_msg());
        $indent = $context->indent !== '' ? $context->indent : (self::containsDocumentMarker($value) ? '  ' : '');
        $result = '';
        $start = 0;
        $length = strlen($json);

        for ($offset = 0; $offset < $length; ++$offset) {
            $character = $json[$offset];

            if ($character === ' ' && substr_compare($json, '\n', $offset + 1, 2) === 0) {
                $result .= substr($json, $start, $offset - $start) . '\ ';
                $start = ++$offset;
                $character = '\\';
            }

            if ($character !== '\\') {
                continue;
            }

            $escape = $json[$offset + 1];

            if ($escape === 'u') {
                $code = substr($json, $offset + 2, 4);
                $result .= substr($json, $start, $offset - $start) . match ($code) {
                    '0000' => '\0',
                    '0007' => '\a',
                    '000b' => '\v',
                    '001b' => '\e',
                    '0085' => '\N',
                    '00a0' => '\_',
                    '2028' => '\L',
                    '2029' => '\P',
                    default => str_starts_with($code, '00') ? '\x' . substr($code, 2) : '\u' . $code,
                };
                $offset += 5;
                $start = $offset + 1;
            } elseif ($escape === 'n' && ! $context->implicitKey
                && $json[$offset + 2] !== '"'
                && $length >= $context->options->doubleQuotedMinMultilineLength) {
                // A physical break folds away; the extra break retains the value's newline.
                $result .= substr($json, $start, $offset - $start) . "\n\n";

                while (substr_compare($json, '\n', $offset + 2, 2) === 0 && $json[$offset + 4] !== '"') {
                    $result .= "\n";
                    $offset += 2;
                }

                $result .= $indent;

                if ($json[$offset + 2] === ' ') {
                    $result .= '\\';
                }

                ++$offset;
                $start = $offset + 1;
            } else {
                ++$offset;
            }
        }

        $result = $start === 0 ? $json : $result . substr($json, $start);

        return $context->implicitKey ? $result
            : LineFolder::fold($result, $indent, FoldMode::Quoted, $context->options, $context->indentAtStart);
    }

    /**
     * Quote text with doubled apostrophes when physical whitespace permits it.
     */
    private static function singleQuoted(string $value, StringifyContext $context): string
    {
        if ($context->options->singleQuote === false
            || ($context->implicitKey && str_contains($value, "\n"))
            || preg_match('/[ \t]\n|\n[ \t]/', $value) === 1) {
            return self::doubleQuoted($value, $context);
        }

        $indent = $context->indent !== '' ? $context->indent : (self::containsDocumentMarker($value) ? '  ' : '');
        $result = "'" . (preg_replace_callback(
            '/\n+/',
            static fn (array $match): string => $match[0] . "\n" . $indent,
            str_replace("'", "''", $value)
        ) ?? throw new RuntimeException(preg_last_error_msg())) . "'";

        return $context->implicitKey ? $result
            : LineFolder::fold($result, $indent, FoldMode::Flow, $context->options, $context->indentAtStart);
    }

    /**
     * Choose the quoted style requiring fewer escapes unless explicitly configured.
     */
    private static function quoted(string $value, StringifyContext $context): string
    {
        $preference = $context->options->singleQuote;
        $hasDouble = str_contains($value, '"');
        $hasSingle = str_contains($value, "'");

        return $preference !== false && (($hasDouble && ! $hasSingle) || ($hasDouble === $hasSingle && $preference === true))
            ? self::singleQuoted($value, $context)
            : self::doubleQuoted($value, $context);
    }

    /**
     * Derive block indentation, chomping and folding from the actual scalar content.
     */
    private static function block(
        string $value,
        StringifyContext $context,
        ?ScalarStyle $style,
        ?string $comment,
    ): string {
        $preference = $context->options->blockQuote;

        if ($preference === false || strspn($value, " \t\n") === strlen($value)
            || preg_match('/\n[\t ]+\z/', $value) === 1) {
            return self::quoted($value, $context);
        }

        $indent = $context->indent !== '' ? $context->indent : str_repeat(' ', $context->blockIndentStep);
        $literal = match (true) {
            $preference === BlockStyle::Literal => true,
            $preference === BlockStyle::Folded, $style === ScalarStyle::Folded => false,
            $style === ScalarStyle::Literal => true,
            default => ! self::lineOverLimit($value, $context->options->lineWidth, strlen($indent)),
        };
        $startsWithSpace = false;
        $startNewline = -1;

        for ($offset = 0, $length = strlen($value); $offset < $length; ++$offset) {
            if ($value[$offset] === ' ') {
                $startsWithSpace = true;
            } elseif ($value[$offset] === "\n") {
                $startNewline = $offset;
            } else {
                break;
            }
        }

        if ($startsWithSpace && $context->blockIndentStep > 9) {
            return self::quoted($value, $context);
        }

        $endStart = strlen($value);

        while ($endStart > 0 && str_contains("\n\t ", $value[$endStart - 1])) {
            --$endStart;
        }

        $end = substr($value, $endStart);
        $newline = strpos($end, "\n");
        $chomp = $newline === false ? '-' : ($newline !== strlen($end) - 1 ? '+' : '');

        if ($end !== '') {
            $value = substr($value, 0, $endStart);

            if (str_ends_with($end, "\n")) {
                $end = substr($end, 0, -1);
            }

            $end = preg_replace_callback('/(?<!\n)\n++(?!\n|\z)/', static fn (array $match): string => $match[0] . $indent, $end)
                ?? throw new RuntimeException(preg_last_error_msg());
        }

        $start = substr($value, 0, $startNewline + 1);
        $value = substr($value, strlen($start));
        $start = preg_replace_callback('/\n+/', static fn (array $match): string => $match[0] . $indent, $start)
            ?? throw new RuntimeException(preg_last_error_msg());
        $header = ($startsWithSpace ? (string) $context->blockIndentStep : '') . $chomp;

        if ($comment !== null && $comment !== '') {
            $header .= ' ' . $context->comment(preg_replace('/ ?[\r\n]+/', ' ', $comment) ?? throw new RuntimeException(preg_last_error_msg()));
            $context->commentConsumed = true;
        }

        if ($chomp === '+') {
            $context->chompKeep = true;
        }

        if (! $literal) {
            $folded = preg_replace('/\n+/', "\n$0", $value)
                ?? throw new RuntimeException(preg_last_error_msg());
            $folded = preg_replace('/(?:^|\n)([\t ][^\n]*)(?:([\n\t ]*)\n(?![\n\t ]))?/', '$1$2', $folded)
                ?? throw new RuntimeException(preg_last_error_msg());
            $folded = preg_replace_callback('/\n+/', static fn (array $match): string => $match[0] . $indent, $folded)
                ?? throw new RuntimeException(preg_last_error_msg());
            $fallback = false;
            $onOverflow = $preference === BlockStyle::Folded || $style === ScalarStyle::Folded ? null
                : static function () use (&$fallback): void { $fallback = true; };
            $body = LineFolder::fold($start . $folded . $end, $indent, FoldMode::Block, $context->options, strlen($indent), onOverflow: $onOverflow);

            if (! $fallback) {
                return '>' . $header . "\n" . $indent . $body;
            }
        }

        $body = preg_replace_callback('/\n+/', static fn (array $match): string => $match[0] . $indent, $value)
            ?? throw new RuntimeException(preg_last_error_msg());

        return '|' . $header . "\n" . $indent . $start . $body . $end;
    }

    /**
     * Keep plain scalars only where both grammar and schema preserve string meaning.
     */
    private static function plain(
        string $value,
        StringifyContext $context,
        ?ScalarStyle $style,
        ?string $comment,
    ): string {
        if ($value === '' || ($context->implicitKey && str_contains($value, "\n"))
            || ($context->inFlow && strpbrk($value, '[]{},') !== false)) {
            return self::quoted($value, $context);
        }

        if (preg_match('/\A[\n\t ,\[\]{}#&*!|>\'"%@`]|\A[?:-](?:[ \t\n]|\z)|:[ \t\n]|\n[ \t]|[ \t]\n|[\n\t ]#|[\n\t :]\z/', $value) === 1) {
            return $context->implicitKey || $context->inFlow || ! str_contains($value, "\n")
                ? self::quoted($value, $context)
                : self::block($value, $context, $style, $comment);
        }

        if (! $context->implicitKey && ! $context->inFlow && $style !== ScalarStyle::Plain && str_contains($value, "\n")) {
            return self::block($value, $context, $style, $comment);
        }

        if (self::containsDocumentMarker($value)) {
            if ($context->depth === 1 || $context->indent === '') {
                return $context->implicitKey || $context->inFlow ? self::quoted($value, $context)
                    : self::block($value, $context, $style, $comment);
            }

            // A first-level key sits at column zero, where a marker would start a document.
            if ($context->implicitKey && strlen($context->indent) === $context->options->indent) {
                return self::quoted($value, $context);
            }
        }

        foreach ([$context->schema, $context->schema->compatibility] as $schema) {
            $definition = $schema?->matchScalar($value, $context->implicitKey);

            if (($definition !== null && $definition->name() !== 'tag:yaml.org,2002:str') || $schema?->strictScalars) {
                return self::quoted($value, $context);
            }
        }

        $result = preg_replace_callback('/\n+/', static fn (array $match): string => $match[0] . "\n" . $context->indent, $value)
            ?? throw new RuntimeException(preg_last_error_msg());

        return $context->implicitKey ? $result
            : LineFolder::fold($result, $context->indent, FoldMode::Flow, $context->options, $context->indentAtStart);
    }

    /**
     * Recognize markers that already begin a line or could do so after folding.
     */
    private static function containsDocumentMarker(string $value): bool
    {
        return preg_match('/^%|(?:^| )(?:---|\.\.\.)(?=[ \t\n]|\z)/m', $value) === 1;
    }

    /**
     * Check visible line widths without allocating a line or character array.
     */
    private static function lineOverLimit(string $value, int $lineWidth, int $indentLength): bool
    {
        if ($lineWidth === 0 || strlen($value) <= $lineWidth - $indentLength) {
            return false;
        }

        $limit = $lineWidth - $indentLength;

        for ($offset = 0, $width = 0, $length = strlen($value); $offset < $length; ++$offset) {
            if ($value[$offset] === "\n") {
                $width = 0;
            } elseif ((ord($value[$offset]) & 0xC0) !== 0x80 && ++$width > $limit) {
                return true;
            }
        }

        return false;
    }
}
