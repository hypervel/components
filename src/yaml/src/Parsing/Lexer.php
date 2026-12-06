<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Generator;
use RuntimeException;

use function max;
use function preg_last_error_msg;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use function substr_compare;

class Lexer
{
    public const string BOM = "\xef\xbb\xbf";

    public const string DOCUMENT = "\x02";

    public const string FLOW_END = "\x18";

    public const string SCALAR = "\x1f";

    protected const string DOCUMENT_MARKER = '/\G(?:---|\.\.\.)(?=[ \t\r\n]|\z)(?:([ \t]+)(#[^\r\n]*)?)?/';

    protected const string INDICATOR = '~\G(?:(&[^ \t\r\n,\[\]{}]*|!<[^ \t\r\n>]*>?|!(?:[0-9a-z\-\#;/?:@&=+$_.!\x7e*\x27()]|%[0-9a-f]{2})*+)|([-?:])(?=[ \t\r\n]|\z)|([-?:])(?=[,\[\]{}]))([ \t]*)~i';

    protected int $position = 0;

    protected int $length;

    protected bool $flowKey = false;

    protected int $flowLevel = 0;

    protected int $indentNext = 0;

    protected int $indentValue = 0;

    /** @var list<string> */
    protected array $tokens = [];

    /**
     * Create a new lexer invocation.
     */
    protected function __construct(protected string $source)
    {
        $this->length = strlen($source);
    }

    /**
     * Yield source slices and control markers from a complete, validated UTF-8 input.
     *
     * @return Generator<int, string>
     */
    public static function lex(string $source): Generator
    {
        $lexer = new static($source);
        $state = 'stream';

        while ($lexer->position < $lexer->length) {
            /** @var 'document'|'flow'|'line-start'|'stream' $state */
            $state = match ($state) {
                'stream' => $lexer->stream(),
                'line-start' => $lexer->lineStart(),
                'document' => $lexer->document(),
                'flow' => $lexer->flow(),
            };

            foreach ($lexer->tokens as $token) {
                yield $token;
            }

            $lexer->tokens = [];
        }
    }

    /**
     * Find a scalar continuation or reject its indentation or document marker.
     */
    protected function continueScalar(int $offset): int
    {
        if ($this->indentNext > 0) {
            $indent = strspn($this->source, ' ', $offset);
            $content = $offset + $indent;

            return $this->lineBreakLength($content) > 0 || $indent >= $this->indentNext ? $content : -1;
        }

        return preg_match(self::DOCUMENT_MARKER, $this->source, offset: $offset) === 1 ? -1 : $offset;
    }

    /**
     * Read stream trivia and directives before a document.
     *
     * @return 'line-start'|'stream'
     */
    protected function stream(): string
    {
        if (substr_compare($this->source, self::BOM, $this->position, 3) === 0) {
            $this->count(3);

            return 'stream';
        }

        // Token repetitions cannot backtrack into their delimiters, even for very long tags or directives.
        $matched = preg_match('/\G(%(?:[^ \t\r\n]|[ \t](?![\r\n#]))*+)([ \t]*)(#[^\r\n]*)?(?=[\r\n]|\z)/', $this->source, $matches, offset: $this->position);

        if ($matched === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        if ($matched === 1) {
            $this->tokens[] = $matches[1];

            if ($matches[2] !== '') {
                $this->tokens[] = $matches[2];
            }

            if (($matches[3] ?? '') !== '') {
                $this->tokens[] = $matches[3];
            }

            $this->position += strlen($matches[0]);
            $this->newline();

            return 'stream';
        }

        if (preg_match('/\G([ \t]*)(#[^\r\n]*)?(?=[\r\n]|\z)/', $this->source, $matches, offset: $this->position) === 1) {
            if ($matches[1] !== '') {
                $this->tokens[] = $matches[1];
            }

            if (($matches[2] ?? '') !== '') {
                $this->tokens[] = $matches[2];
            }

            $this->position += strlen($matches[0]);
            $this->newline();

            return 'stream';
        }

        // A document suffix may appear without any document on either side.
        if (substr_compare($this->source, '...', $this->position, 3) !== 0 || ! $this->isEmpty($this->position + 3)) {
            $this->tokens[] = self::DOCUMENT;
        }

        return 'line-start';
    }

    /**
     * Read document markers, indentation, and leading block indicators.
     *
     * @return 'document'|'line-start'|'stream'
     */
    protected function lineStart(): string
    {
        if (preg_match(self::DOCUMENT_MARKER, $this->source, $matches, offset: $this->position) === 1) {
            $this->count(3);

            if (($matches[1] ?? '') !== '') {
                $this->tokens[] = $matches[1];
                $this->position += strlen($matches[1]);
            }

            if (($matches[2] ?? '') !== '') {
                $this->tokens[] = $matches[2];
                $this->position += strlen($matches[2]);
            }

            $this->newline();
            $this->indentValue = 0;
            $this->indentNext = 0;

            return str_starts_with($matches[0], '---') ? 'line-start' : 'stream';
        }

        $this->indentValue = $this->spaces(false);

        if ($this->indentNext > $this->indentValue && ! $this->isEmpty($this->position + 1)) {
            $this->indentNext = $this->indentValue;
        }

        while ($this->position < $this->length) {
            $character = $this->source[$this->position];

            if (! str_contains('-?:', $character) || ! $this->isEmpty($this->position + 1)) {
                break;
            }

            $this->count(1);
            $spaces = $this->spaces(true);
            $this->indentNext = $this->indentValue + 1;
            $this->indentValue += $spaces + 1;
        }

        return 'document';
    }

    /**
     * Read the next token within a block document.
     *
     * @return 'document'|'flow'|'line-start'
     */
    protected function document(): string
    {
        $this->spaces(true);
        $this->indicators();
        $character = $this->source[$this->position] ?? '';

        switch ($character) {
            case '#':
                $this->count(strcspn($this->source, "\r\n", $this->position));
                // Comments end at the same physical breaks as scalar lines.
                // no break
            case "\r":
            case "\n":
            case '':
                $this->newline();

                return 'line-start';
            case '{':
            case '[':
                $this->count(1);
                $this->flowKey = false;
                $this->flowLevel = 1;

                return 'flow';
            case '}':
            case ']':
                $this->count(1);
                break;
            case '*':
                $this->count(strcspn($this->source, " ,[]{}\r\n\t", $this->position));
                break;
            case '"':
            case "'":
                $this->quotedScalar($character);
                break;
            case '|':
            case '>':
                $this->blockScalar();

                return 'line-start';
            default:
                $this->plainScalar();
        }

        return 'document';
    }

    /**
     * Read the next token within a flow collection.
     *
     * @return 'document'|'flow'|'line-start'
     */
    protected function flow(): string
    {
        $indent = -1;

        do {
            $newline = $this->newline();
            $spaces = 0;

            if ($newline > 0) {
                $spaces = $this->spaces(false);
                $this->indentValue = $indent = $spaces;
            }

            $spaces += $this->spaces(true);
        } while ($newline + $spaces > 0);

        $character = $this->source[$this->position] ?? '';

        // Accept a closing bracket at its opening line's indentation.
        if ($indent !== -1 && $indent < $this->indentNext && $character !== '#'
            && ! ($indent === $this->indentNext - 1 && $this->flowLevel === 1 && ($character === ']' || $character === '}'))) {
            $this->flowLevel = 0;
            $this->tokens[] = self::FLOW_END;

            return 'line-start';
        }

        if ($indent === 0 && preg_match(self::DOCUMENT_MARKER, $this->source, offset: $this->position) === 1) {
            $this->flowLevel = 0;
            $this->tokens[] = self::FLOW_END;

            return 'line-start';
        }

        while ($character === ',') {
            $this->count(1);
            $this->spaces(true);
            $this->flowKey = false;
            // @phpstan-ignore nullCoalesce.initializedProperty (Consuming a trailing comma can advance the offset to EOF.)
            $character = $this->source[$this->position] ?? '';
        }

        if ($this->indicators()) {
            $character = $this->source[$this->position] ?? '';
        }

        switch ($character) {
            case "\r":
            case "\n":
            case '':
                break;
            case '#':
                $this->count(strcspn($this->source, "\r\n", $this->position));
                break;
            case '{':
            case '[':
                $this->count(1);
                $this->flowKey = false;
                ++$this->flowLevel;
                break;
            case '}':
            case ']':
                $this->count(1);
                $this->flowKey = true;
                --$this->flowLevel;

                return $this->flowLevel > 0 ? 'flow' : 'document';
            case '*':
                $this->count(strcspn($this->source, " ,[]{}\r\n\t", $this->position));
                break;
            case '"':
            case "'":
                $this->flowKey = true;
                $this->quotedScalar($character);
                break;
            case ':':
                if ($this->flowKey || $this->isEmpty($this->position + 1) || ($this->source[$this->position + 1] ?? '') === ',') {
                    $this->flowKey = false;
                    $this->count(1);
                    $this->spaces(true);
                } else {
                    $this->plainScalar();
                }
                break;
            default:
                $this->flowKey = false;
                $this->plainScalar();
        }

        return 'flow';
    }

    /**
     * Read anchors, tags, and collection indicators.
     */
    protected function indicators(): bool
    {
        $hasIndicators = false;

        while (($matched = preg_match(self::INDICATOR, $this->source, $matches, offset: $this->position)) === 1) {
            if ($matches[1] !== '') {
                $this->tokens[] = $matches[1];
            } elseif ($this->flowLevel > 0) {
                $this->tokens[] = $matches[2] !== '' ? $matches[2] : $matches[3];
                $this->flowKey = false;
            } elseif ($matches[2] !== '') {
                $this->tokens[] = $matches[2];
                $this->indentNext = $this->indentValue + 1;
            } else {
                break;
            }

            $hasIndicators = true;

            if ($matches[4] !== '') {
                $this->tokens[] = $matches[4];
            }

            $this->position += strlen($matches[0]);
        }

        if ($matched === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        return $hasIndicators;
    }

    /**
     * Read a quoted scalar through its closing quote or invalid continuation.
     */
    protected function quotedScalar(string $quote): void
    {
        $end = strpos($this->source, $quote, $this->position + 1);

        if ($quote === "'") {
            while ($end !== false && ($this->source[$end + 1] ?? '') === "'") {
                $end = strpos($this->source, "'", $end + 2);
            }
        } else {
            while ($end !== false) {
                $escapes = 0;

                while (($this->source[$end - $escapes - 1] ?? '') === '\\') {
                    ++$escapes;
                }

                if ($escapes % 2 === 0) {
                    break;
                }

                $end = strpos($this->source, '"', $end + 1);
            }
        }

        if ($end === false) {
            $this->count($this->length - $this->position);

            return;
        }

        $limit = $end;
        // Search only inside this scalar; rescanning a long flow line for every quote is quadratic.
        $newline = $this->position + strcspn($this->source, "\r\n", $this->position, $limit - $this->position);

        while ($newline < $limit) {
            $continuation = $this->continueScalar($newline + $this->lineBreakLength($newline));

            if ($continuation === -1) {
                $limit = $newline - 1;
                break;
            }

            $newline = $continuation + strcspn($this->source, "\r\n", $continuation, $limit - $continuation);
        }

        $this->count($limit + 1 - $this->position);
    }

    /**
     * Read a block scalar header and its indented content.
     */
    protected function blockScalar(): void
    {
        preg_match('/\G([|>][^ \t\r\n#]*)([ \t]*)([^\r\n]*)/', $this->source, $matches, offset: $this->position);
        $header = $matches[1];
        $explicitIndent = -1;
        $keep = false;

        for ($index = 1, $length = strlen($header); $index < $length; ++$index) {
            if ($header[$index] === '+') {
                $keep = true;
            } elseif ($header[$index] >= '1' && $header[$index] <= '9') {
                $explicitIndent = (int) $header[$index] - 1;
            }
        }

        $this->tokens[] = $header;

        if ($matches[2] !== '') {
            $this->tokens[] = $matches[2];
        }

        if ($matches[3] !== '') {
            $this->tokens[] = $matches[3];
        }

        $this->position += strlen($matches[0]);
        $this->newline();
        $lineStart = $this->position;

        do {
            $indent = strspn($this->source, ' ', $lineStart);
            $content = $lineStart + $indent;
            $breakLength = $this->lineBreakLength($content);

            if ($breakLength > 0) {
                $lineStart = $content + $breakLength;
            }
        } while ($breakLength > 0);

        $end = $lineStart;

        if ($indent >= $this->indentNext) {
            $this->indentNext = $explicitIndent === -1 ? $indent : $explicitIndent + max(1, $this->indentNext);

            while ($lineStart < $this->length) {
                $content = $this->continueScalar($lineStart);

                if ($content === -1) {
                    break;
                }

                $newline = $content + strcspn($this->source, "\r\n", $content);
                $end = $lineStart = $newline + $this->lineBreakLength($newline);
            }
        }

        $afterSpaces = $end + strspn($this->source, ' ', $end);

        // Keep insufficiently indented tabs so the scalar resolver can reject them.
        if (($this->source[$afterSpaces] ?? '') === "\t") {
            $end = $afterSpaces + strspn($this->source, " \t\r\n", $afterSpaces);
        } elseif (! $keep) {
            while ($end > $this->position) {
                $last = $end - 1;

                if (($this->source[$last] ?? '') === "\n") {
                    --$last;

                    if (($this->source[$last] ?? '') === "\r") {
                        --$last;
                    }
                } elseif (($this->source[$last] ?? '') === "\r") {
                    --$last;
                }

                $contentEnd = $last + 1;

                while ($last >= $this->position && $this->source[$last] === ' ') {
                    --$last;
                }

                $start = $last + 1;

                if ($last >= $this->position && $this->lineBreakLength($last) > 0 && $contentEnd - $start <= $this->indentNext) {
                    $end = $start;
                } else {
                    break;
                }
            }
        }

        $this->tokens[] = self::SCALAR;
        $this->tokens[] = substr($this->source, $this->position, $end - $this->position);
        $this->position = $end;
    }

    /**
     * Read a plain scalar up to its next token boundary.
     */
    protected function plainScalar(): void
    {
        $inFlow = $this->flowLevel > 0;
        $stopCharacters = $inFlow ? ": \t\r\n,[]{}" : ": \t\r\n";
        $end = $this->position;

        for ($index = $this->position; $index < $this->length; ++$index) {
            $length = strcspn($this->source, $stopCharacters, $index);

            if ($length > 0) {
                $index += $length;
                $end = $index;

                if ($index === $this->length) {
                    break;
                }
            }

            $character = $this->source[$index];
            $next = $this->source[$index + 1] ?? '';

            if ($character === ':') {
                if ($this->isEmpty($index + 1) || ($inFlow && $next !== '' && str_contains(',[]{}', $next))) {
                    break;
                }

                $end = $index + 1;
            } elseif ($this->isEmpty($index)) {
                $breakLength = $this->lineBreakLength($index);

                if ($breakLength > 0) {
                    $index += $breakLength - 1;
                    $next = $this->source[$index + 1] ?? '';
                }

                if ($next === '#' || ($inFlow && $next !== '' && str_contains(',[]{}', $next))) {
                    break;
                }

                if ($breakLength > 0) {
                    $continuation = $this->continueScalar($index + 1);

                    if ($continuation === -1) {
                        break;
                    }

                    $index = max($index, $continuation - 2);
                }
            } else {
                break;
            }
        }

        $this->tokens[] = self::SCALAR;
        $this->tokens[] = substr($this->source, $this->position, $end - $this->position);
        $this->position = $end;
    }

    /**
     * Determine whether an offset contains separation whitespace or ends the input.
     */
    protected function isEmpty(int $offset): bool
    {
        return $offset >= $this->length || str_contains(" \t\r\n", $this->source[$offset]);
    }

    /**
     * Return the byte length of a physical line break at the given offset.
     */
    protected function lineBreakLength(int $offset): int
    {
        return match ($this->source[$offset] ?? '') {
            "\n" => 1,
            "\r" => ($this->source[$offset + 1] ?? '') === "\n" ? 2 : 1,
            default => 0,
        };
    }

    /**
     * Consume the given number of bytes as a source token.
     */
    protected function count(int $length): int
    {
        if ($length > 0) {
            $this->tokens[] = substr($this->source, $this->position, $length);
            $this->position += $length;
        }

        return $length;
    }

    /**
     * Consume the next physical line break.
     */
    protected function newline(): int
    {
        return $this->count($this->lineBreakLength($this->position));
    }

    /**
     * Consume spaces and optionally tabs.
     */
    protected function spaces(bool $allowTabs): int
    {
        return $this->count(strspn($this->source, $allowTabs ? " \t" : ' ', $this->position));
    }
}
