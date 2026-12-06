<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\ErrorToken;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;

use function max;
use function min;
use function str_repeat;
use function strcspn;
use function strlen;
use function strspn;
use function substr;

class BlockScalarResolver
{
    /**
     * Resolve block text without applying a schema.
     *
     * @param null|Closure(Diagnostic): void $onError
     * @return array{value: string, style: ?ScalarStyle, comment: string, range: array{int, int, int}}
     */
    public static function resolve(BlockScalar $scalar, bool $strict = true, bool $atRoot = false, ?Closure $onError = null): array
    {
        $header = self::header($scalar, $strict, $onError);

        if ($header === null) {
            return ['value' => '', 'style' => null, 'comment' => '', 'range' => [$scalar->offset, $scalar->offset, $scalar->offset]];
        }

        $source = $scalar->source;
        $length = strlen($source);
        $bodyOffset = $scalar->offset + $header['length'];
        Input::validateCharacters($source, $bodyOffset, onError: $onError);
        $end = $bodyOffset + $length;
        $trimIndent = $scalar->indent + $header['indent'];
        $firstText = null;
        $chompStart = 0;
        $lineCount = 0;
        $contentLineCount = 0;

        // Classify content only after accounting for explicit indentation.
        for ($position = 0; $position < $length; $position = $next) {
            $indent = strspn($source, ' ', $position);
            $lineEnd = $position + strcspn($source, "\r\n", $position);
            $next = $lineEnd < $length ? $lineEnd + (($source[$lineEnd] === "\r" && ($source[$lineEnd + 1] ?? '') === "\n") ? 2 : 1) : $length;
            $hasText = $position + $indent < $lineEnd;
            ++$lineCount;

            if ($firstText === null) {
                if (! $hasText && $header['indent'] === 0) {
                    $trimIndent = max($trimIndent, $indent);
                } elseif ($hasText) {
                    if ($indent < $trimIndent) {
                        self::report($onError, 'MISSING_CHAR', 'Block scalars with more-indented leading empty lines must use an explicit indentation indicator.', $bodyOffset + $position + $indent, $bodyOffset + $lineEnd);
                    }

                    if ($header['indent'] === 0) {
                        $trimIndent = $indent;
                    }

                    $firstText = $position;

                    if ($trimIndent === 0 && ! $atRoot) {
                        self::report($onError, 'BAD_INDENT', 'Block scalar values in collections must be indented.', $bodyOffset + $position, $bodyOffset + $lineEnd);
                    }
                }
            }

            if ($hasText || $indent > $trimIndent) {
                $chompStart = $next;
                $contentLineCount = $lineCount;
            }
        }

        if ($chompStart === 0) {
            $value = $header['chomp'] === '+' ? str_repeat("\n", $lineCount) : '';

            return ['value' => $value, 'style' => $header['style'], 'comment' => $header['comment'], 'range' => [$scalar->offset, $end, $end]];
        }

        $value = '';
        $separator = '';
        $previousMoreIndented = false;

        for ($position = 0; $position < $chompStart; $position = $next) {
            $indent = strspn($source, ' ', $position);
            $lineEnd = $position + strcspn($source, "\r\n", $position);
            $next = $lineEnd < $length ? $lineEnd + (($source[$lineEnd] === "\r" && ($source[$lineEnd + 1] ?? '') === "\n") ? 2 : 1) : $length;
            $textStart = $position + $indent;

            if ($textStart < $lineEnd && $indent < $trimIndent) {
                $basis = $header['indent'] === 0 ? 'first line' : 'explicit indentation indicator';
                self::report($onError, 'BAD_INDENT', "Block scalar lines must not be less indented than their {$basis}.", $bodyOffset + $textStart, $bodyOffset + $lineEnd);
            }

            $contentStart = $position + min($indent, $trimIndent);
            $content = substr($source, $contentStart, $lineEnd - $contentStart);

            if ($firstText === null || $position < $firstText) {
                $value .= $content;

                if ($next < $chompStart) {
                    $value .= "\n";
                }
            } elseif ($header['style'] === ScalarStyle::Literal) {
                $value .= $separator . $content;
                $separator = "\n";
            } elseif ($indent > $trimIndent || ($source[$textStart] ?? '') === "\t") {
                if ($separator === ' ') {
                    $separator = "\n";
                } elseif (! $previousMoreIndented && $separator === "\n") {
                    $separator = "\n\n";
                }

                $value .= $separator . $content;
                $separator = "\n";
                $previousMoreIndented = true;
            } elseif ($content === '') {
                if ($separator === "\n") {
                    $value .= "\n";
                } else {
                    $separator = "\n";
                }
            } else {
                $value .= $separator . $content;
                $separator = ' ';
                $previousMoreIndented = false;
            }
        }

        // EOF also terminates a nonempty final body line; an absent body does not.
        $value .= match ($header['chomp']) {
            '-' => '',
            '+' => str_repeat("\n", 1 + $lineCount - $contentLineCount),
            default => "\n",
        };

        return ['value' => $value, 'style' => $header['style'], 'comment' => $header['comment'], 'range' => [$scalar->offset, $end, $end]];
    }

    /**
     * Read the scalar's style, indentation, chomping and header comment.
     *
     * @param null|Closure(Diagnostic): void $onError
     * @return null|array{style: ScalarStyle, indent: int, chomp: string, comment: string, length: int}
     */
    private static function header(BlockScalar $scalar, bool $strict, ?Closure $onError): ?array
    {
        $token = $scalar->properties[0] ?? null;

        if (! $token instanceof SourceToken || $token->type !== TokenType::BlockScalarHeader) {
            self::report($onError, 'IMPOSSIBLE', 'Block scalar header not found.', $scalar->offset, $scalar->offset);

            return null;
        }

        $source = $token->source;
        $length = strlen($source);
        $style = $source[0] === '|' ? ScalarStyle::Literal : ScalarStyle::Folded;
        $indent = 0;
        $chomp = '';
        $error = null;

        for ($index = 1; $index < $length; ++$index) {
            $character = $source[$index];

            if ($chomp === '' && ($character === '-' || $character === '+')) {
                $chomp = $character;
            } elseif ($indent === 0 && $character >= '1' && $character <= '9') {
                $indent = (int) $character;
            } elseif ($error === null) {
                $error = $scalar->offset + $index;
            }
        }

        if ($error !== null) {
            self::report($onError, 'UNEXPECTED_TOKEN', 'Block scalar header includes extra characters.', $error, $scalar->offset + $length);
        }

        $hasSpace = false;
        $comment = '';

        foreach ($scalar->properties as $index => $property) {
            if ($index === 0) {
                continue;
            }

            $source = $property->toSource();
            $length += strlen($source);

            switch ($property->type) {
                case TokenType::Space:
                    $hasSpace = true;
                    break;
                case TokenType::Newline:
                    break;
                case TokenType::Comment:
                    Input::validateCharacters($source, $property->offset, onError: $onError);

                    if ($strict && ! $hasSpace) {
                        self::report($onError, 'MISSING_CHAR', 'Comments must be separated from other tokens by whitespace.', $property->offset, $property->offset + strlen($source));
                    }

                    $comment = substr($source, 1);
                    break;
                default:
                    $message = $property instanceof ErrorToken ? $property->message : "Unexpected token in block scalar header: {$property->type->value}";
                    self::report($onError, 'UNEXPECTED_TOKEN', $message, $property->offset, $property->offset + strlen($source));
            }
        }

        return ['style' => $style, 'indent' => $indent, 'chomp' => $chomp, 'comment' => $comment, 'length' => $length];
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
