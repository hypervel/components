<?php

declare(strict_types=1);

namespace Hypervel\Database;

use JsonSerializable;
use Stringable;

use function bin2hex;
use function rewind;
use function stream_get_contents;

readonly class BinaryParameter implements JsonSerializable, Stringable
{
    /**
     * Create a new binary parameter instance.
     */
    public function __construct(public string $value)
    {
    }

    /**
     * Create a binary parameter from a stream and rewind it.
     *
     * @param resource $stream
     */
    public static function fromStream(mixed $stream): static
    {
        $value = stream_get_contents($stream, offset: 0);
        rewind($stream);

        return new static($value);
    }

    /**
     * Render arbitrary bytes as readable text in JSON diagnostics.
     */
    public function jsonSerialize(): string
    {
        return '0x' . bin2hex($this->value);
    }

    /**
     * Return the binary parameter value.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
