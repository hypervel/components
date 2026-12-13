<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Generator;
use InvalidArgumentException;

use function in_array;
use function max;
use function preg_match;
use function str_contains;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use function trim;

class SqlLexer
{
    /**
     * Locate positional and native placeholders without interpreting their types.
     *
     * @return Generator<int, array{offset: int, length: int, name: null|string, type: null|string}>
     */
    public function placeholders(string $sql): Generator
    {
        // Without comments, native parameters, heredocs or Unicode quotes, only
        // ordinary quoted tokens can hide a question mark. Subclasses own tokens().
        if (static::class === self::class && ! str_contains($sql, '{') && ! str_contains($sql, '$')
            && ! str_contains($sql, '--') && ! str_contains($sql, '//') && ! str_contains($sql, '/*')
            && ! str_contains($sql, '# ') && ! str_contains($sql, '#!') && ! str_contains($sql, "\xe2")) {
            $length = strlen($sql);
            $offset = 0;

            while ($offset < $length) {
                $offset += strcspn($sql, "?'\"`", $offset);

                if ($offset === $length) {
                    break;
                }

                if ($sql[$offset] === '?') {
                    yield ['offset' => $offset, 'length' => 1, 'name' => null, 'type' => null];
                    ++$offset;
                } else {
                    $offset = $this->quotedEnd($sql, $offset, $sql[$offset]);
                }
            }

            return;
        }

        $tokens = $this->tokens($sql);

        foreach ($tokens as $offset => $length) {
            if ($length !== 1) {
                continue;
            }

            if ($sql[$offset] === '?') {
                yield ['offset' => $offset, 'length' => 1, 'name' => null, 'type' => null];
            } elseif ($sql[$offset] === '{') {
                $placeholder = $this->readNamedPlaceholder($sql, $tokens);

                if ($placeholder !== null) {
                    yield $placeholder;
                }
            }
        }
    }

    /**
     * Split SQL at statement delimiters outside quotes and comments.
     *
     * @return Generator<int, string>
     */
    public function statements(string $sql): Generator
    {
        $start = 0;
        $hasStatement = false;

        foreach ($this->tokens($sql) as $offset => $length) {
            if ($length === 1 && $sql[$offset] === ';') {
                if ($hasStatement) {
                    yield trim(substr($sql, $start, $offset - $start));
                }

                $start = $offset + 1;
                $hasStatement = false;
            } else {
                $hasStatement = true;
            }
        }

        if ($hasStatement) {
            yield trim(substr($sql, $start));
        }
    }

    /**
     * Read a native declaration while leaving validation to the binding resolver.
     *
     * @param Generator<int, int> $tokens
     * @return null|array{offset: int, length: int, name: string, type: string}
     */
    protected function readNamedPlaceholder(string $sql, Generator $tokens): ?array
    {
        $start = $tokens->key();
        $tokens->next();

        if (! $tokens->valid()) {
            return null;
        }

        $name = substr($sql, $tokens->key(), $tokens->current());

        if (preg_match('/\A[a-zA-Z0-9_$]+\z/', $name) !== 1) {
            return null;
        }

        $tokens->next();

        if (! $tokens->valid() || $tokens->current() !== 1 || $sql[$tokens->key()] !== ':') {
            return null;
        }

        $typeStart = $tokens->key() + 1;

        while ($tokens->valid()) {
            if ($tokens->current() === 1 && $sql[$tokens->key()] === '}') {
                return [
                    'offset' => $start,
                    'length' => $tokens->key() + 1 - $start,
                    'name' => $name,
                    'type' => trim(substr($sql, $typeStart, $tokens->key() - $typeStart)),
                ];
            }

            $tokens->next();
        }

        return null;
    }

    /**
     * Yield non-comment token offsets and byte lengths for both SQL consumers.
     *
     * @return Generator<int, int>
     */
    protected function tokens(string $sql): Generator
    {
        $length = strlen($sql);
        $offset = 0;

        while ($offset < $length) {
            $offset += strspn($sql, " \t\n\r\f\v", $offset);

            if ($offset === $length) {
                break;
            }

            $start = $offset;
            $character = $sql[$offset];
            $next = $sql[$offset + 1] ?? '';

            if (($character === '-' && $next === '-')
                || ($character === '/' && $next === '/')
                || ($character === '#' && ($next === ' ' || $next === '!'))
            ) {
                $offset = strpos($sql, "\n", $offset + 2);

                if ($offset === false) {
                    break;
                }

                continue;
            }

            if ($character === '/' && $next === '*') {
                $offset = $this->commentEnd($sql, $offset);

                continue;
            }

            if ($character === "'" || $character === '"' || $character === '`') {
                $offset = $this->quotedEnd($sql, $offset, $character);
            } elseif ($character === "\xe2" && in_array($quote = substr($sql, $offset, 3), ['‘', '“'], true)) {
                $end = strpos($sql, $quote === '‘' ? '’' : '”', $offset + 3);

                if ($end === false) {
                    throw new InvalidArgumentException("Unterminated SQL quote at byte {$offset}.");
                }

                $offset = $end + 3;
            } elseif ($character === '$'
                && preg_match('/\G\$[a-zA-Z0-9_]*\$/', $sql, $matches, offset: $offset) === 1
                && ($end = strpos($sql, $matches[0], $offset + strlen($matches[0]))) !== false
            ) {
                $offset = $end + strlen($matches[0]);
            } else {
                $offset += max(1, strspn($sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$', $offset));
            }

            yield $start => $offset - $start;
        }
    }

    /**
     * Skip a quoted token, including doubled quotes and backslash escapes.
     */
    protected function quotedEnd(string $sql, int $offset, string $quote): int
    {
        $start = $offset++;
        $length = strlen($sql);

        while ($offset < $length) {
            $offset += strcspn($sql, $quote . '\\', $offset);

            if ($offset === $length) {
                break;
            }

            if ($sql[$offset] === '\\' || ($sql[$offset + 1] ?? null) === $quote) {
                $offset += 2;
            } else {
                return $offset + 1;
            }
        }

        throw new InvalidArgumentException("Unterminated SQL quote at byte {$start}.");
    }

    /**
     * Skip a block comment, retaining ClickHouse's nested-comment semantics.
     */
    protected function commentEnd(string $sql, int $offset): int
    {
        $start = $offset;
        $length = strlen($sql);
        $offset += 2;
        $depth = 1;

        while ($offset < $length) {
            $offset += strcspn($sql, '/*', $offset);
            $pair = substr($sql, $offset, 2);

            if ($pair === '/*') {
                ++$depth;
                $offset += 2;
            } elseif ($pair === '*/') {
                $offset += 2;

                if (--$depth === 0) {
                    return $offset;
                }
            } else {
                ++$offset;
            }
        }

        throw new InvalidArgumentException("Unterminated SQL comment at byte {$start}.");
    }
}
