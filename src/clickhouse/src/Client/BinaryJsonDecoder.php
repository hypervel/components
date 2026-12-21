<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use JsonException;
use stdClass;

use function json_decode;
use function json_last_error;
use function json_last_error_msg;
use function preg_match;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strspn;
use function substr;

class BinaryJsonDecoder
{
    /**
     * Decode JSON while preserving binary bytes in ClickHouse String values.
     *
     * @throws JsonException
     */
    public function decode(string $json, bool $preserveNumbers = false): mixed
    {
        if (! $preserveNumbers) {
            $value = json_decode($json, flags: JSON_BIGINT_AS_STRING);
            $error = json_last_error();

            if ($error === JSON_ERROR_NONE) {
                return $value;
            }

            if ($error !== JSON_ERROR_UTF8) {
                throw new JsonException(json_last_error_msg(), $error);
            }
        }

        $offset = 0;
        $value = $this->readValue($json, $offset, 1, $preserveNumbers);
        $this->skipWhitespace($json, $offset);

        if ($offset !== strlen($json)) {
            throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
        }

        return $value;
    }

    /**
     * Read a JSON value without requiring UTF-8 inside string tokens.
     */
    protected function readValue(string $json, int &$offset, int $depth, bool $preserveNumbers = false): mixed
    {
        $this->skipWhitespace($json, $offset);
        $character = $json[$offset] ?? '';

        if ($character === '"') {
            return $this->readString($json, $offset);
        }

        // Retain the native decoder's default nesting limit on the binary path.
        if (($character === '[' || $character === '{') && $depth >= 512) {
            throw new JsonException('Maximum stack depth exceeded', JSON_ERROR_DEPTH);
        }

        if ($character === '[') {
            return $this->readArray($json, $offset, $depth + 1, $preserveNumbers);
        }

        if ($character === '{') {
            return $this->readObject($json, $offset, $depth + 1, $preserveNumbers);
        }

        if (preg_match('/\G(?:true|false|null|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)/', $json, $matches, offset: $offset) !== 1) {
            throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
        }

        $offset += strlen($matches[0]);

        return match ($matches[0]) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $preserveNumbers
                ? new JsonNumber($matches[0])
                : json_decode($matches[0], flags: JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR),
        };
    }

    /**
     * Read a JSON array with its original value order.
     *
     * @return list<mixed>
     */
    protected function readArray(string $json, int &$offset, int $depth, bool $preserveNumbers = false): array
    {
        ++$offset;
        $this->skipWhitespace($json, $offset);
        $values = [];

        if (($json[$offset] ?? '') === ']') {
            ++$offset;

            return $values;
        }

        do {
            $values[] = $this->readValue($json, $offset, $depth, $preserveNumbers);
            $this->skipWhitespace($json, $offset);
            $delimiter = $json[$offset++] ?? '';

            if ($delimiter === ']') {
                return $values;
            }
        } while ($delimiter === ',');

        throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
    }

    /**
     * Read a JSON object with native last-member-wins semantics.
     */
    protected function readObject(string $json, int &$offset, int $depth, bool $preserveNumbers = false): stdClass
    {
        ++$offset;
        $this->skipWhitespace($json, $offset);
        $value = new stdClass;

        if (($json[$offset] ?? '') === '}') {
            ++$offset;

            return $value;
        }

        do {
            $this->skipWhitespace($json, $offset);

            if (($json[$offset] ?? '') !== '"') {
                throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
            }

            $key = $this->readString($json, $offset);

            if (str_starts_with($key, "\0")) {
                throw new JsonException('The decoded property name is invalid', JSON_ERROR_INVALID_PROPERTY_NAME);
            }

            $this->skipWhitespace($json, $offset);

            if (($json[$offset++] ?? '') !== ':') {
                throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
            }

            $value->{$key} = $this->readValue($json, $offset, $depth, $preserveNumbers);
            $this->skipWhitespace($json, $offset);
            $delimiter = $json[$offset++] ?? '';

            if ($delimiter === '}') {
                return $value;
            }
        } while ($delimiter === ',');

        throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
    }

    /**
     * Decode escapes while retaining raw bytes between them.
     */
    protected function readString(string $json, int &$offset): string
    {
        ++$offset;
        $length = strlen($json);
        $value = '';

        while ($offset < $length) {
            $end = $offset + strcspn($json, '"\\', $offset);
            $bytes = substr($json, $offset, $end - $offset);

            if (preg_match('/[\x00-\x1f]/', $bytes) === 1) {
                throw new JsonException('Control character error, possibly incorrectly encoded', JSON_ERROR_CTRL_CHAR);
            }

            $value .= $bytes;
            $offset = $end;

            if (($json[$offset] ?? '') === '"') {
                ++$offset;

                return $value;
            }

            if (($json[$offset + 1] ?? '') === 'u'
                && preg_match('/\G(?:\\\u[0-9a-fA-F]{4})+/', $json, $matches, offset: $offset) === 1
            ) {
                $value .= json_decode('"' . $matches[0] . '"', flags: JSON_THROW_ON_ERROR);
                $offset += strlen($matches[0]);

                continue;
            }

            $value .= match ($json[$offset + 1] ?? '') {
                '"' => '"',
                '\\' => '\\',
                '/' => '/',
                'b' => "\x08",
                'f' => "\x0c",
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                default => throw new JsonException('Syntax error', JSON_ERROR_SYNTAX),
            };
            $offset += 2;
        }

        throw new JsonException('Syntax error', JSON_ERROR_SYNTAX);
    }

    /**
     * Skip JSON's permitted whitespace characters.
     */
    protected function skipWhitespace(string $json, int &$offset): void
    {
        $offset += strspn($json, " \t\r\n", $offset);
    }
}
