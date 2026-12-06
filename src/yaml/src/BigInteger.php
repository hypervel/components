<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use InvalidArgumentException;

use function ltrim;
use function preg_match;

readonly class BigInteger
{
    /**
     * Create an integer from its canonical decimal representation.
     */
    private function __construct(private string $value)
    {
    }

    /**
     * Create an exact integer from signed decimal digits.
     */
    public static function fromString(string $value): static
    {
        if (preg_match('/\A[+-]?[0-9]+\z/', $value) !== 1) {
            throw new InvalidArgumentException('An integer must contain decimal digits with an optional leading sign.');
        }

        $negative = $value[0] === '-';
        $digits = ltrim(ltrim($value, '+-'), '0');
        $value = $digits === '' ? '0' : ($negative ? '-' . $digits : $digits);

        return new static($value);
    }

    /**
     * Return the canonical signed decimal digits.
     */
    public function toString(): string
    {
        return $this->value;
    }

    /**
     * Return the integer's exact string representation.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
