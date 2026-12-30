<?php

declare(strict_types=1);

namespace Hypervel\Testing\Fluent\Concerns;

use Closure;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;
use UnitEnum;

use function array_any;
use function array_is_list;
use function explode;
use function get_debug_type;
use function gettype;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function ksort;
use function sprintf;
use function strtolower;
use function var_export;

trait Matching
{
    /**
     * Assert that the property matches the expected value.
     *
     * @return $this
     */
    public function where(string $key, mixed $expected): static
    {
        $this->has($key);

        $actual = $this->prop($key);

        if ($expected instanceof Closure) {
            PHPUnit::assertTrue(
                $expected(is_array($actual) ? new Collection($actual) : $actual),
                sprintf('Property [%s] was marked as invalid using a closure.', $this->dotPath($key))
            );

            return $this;
        }

        $expected = $expected instanceof Arrayable
            ? $expected->toArray()
            : enum_value($expected);

        $this->ensureSorted($expected);
        $this->ensureSorted($actual);

        PHPUnit::assertSame(
            $expected,
            $actual,
            sprintf('Property [%s] does not match the expected value.', $this->dotPath($key))
        );

        return $this;
    }

    /**
     * Assert that the property does not match the expected value.
     *
     * @return $this
     */
    public function whereNot(string $key, mixed $expected): static
    {
        $this->has($key);

        $actual = $this->prop($key);

        if ($expected instanceof Closure) {
            PHPUnit::assertFalse(
                $expected(is_array($actual) ? new Collection($actual) : $actual),
                sprintf('Property [%s] was marked as invalid using a closure.', $this->dotPath($key))
            );

            return $this;
        }

        $expected = $expected instanceof Arrayable
            ? $expected->toArray()
            : enum_value($expected);

        $this->ensureSorted($expected);
        $this->ensureSorted($actual);

        PHPUnit::assertNotSame(
            $expected,
            $actual,
            sprintf(
                'Property [%s] contains a value that should be missing: [%s, %s]',
                $this->dotPath($key),
                $key,
                is_scalar($expected) ? $expected : get_debug_type($expected)
            )
        );

        return $this;
    }

    /**
     * Assert that the property is null.
     *
     * @return $this
     */
    public function whereNull(string $key): static
    {
        $this->has($key);

        $actual = $this->prop($key);

        PHPUnit::assertNull(
            $actual,
            sprintf(
                'Property [%s] should be null.',
                $this->dotPath($key),
            )
        );

        return $this;
    }

    /**
     * Assert that the property is not null.
     *
     * @return $this
     */
    public function whereNotNull(string $key): static
    {
        $this->has($key);

        $actual = $this->prop($key);

        PHPUnit::assertNotNull(
            $actual,
            sprintf(
                'Property [%s] should not be null.',
                $this->dotPath($key),
            )
        );

        return $this;
    }

    /**
     * Assert that the property is of the expected type.
     *
     * @param array<int, string>|string $expected
     * @return $this
     */
    public function whereType(string $key, array|string $expected): static
    {
        $this->has($key);

        $actual = $this->prop($key);

        if (! is_array($expected)) {
            $expected = explode('|', $expected);
        }

        PHPUnit::assertContains(
            strtolower(gettype($actual)),
            $expected,
            sprintf('Property [%s] is not of expected type [%s].', $this->dotPath($key), implode('|', $expected))
        );

        return $this;
    }

    /**
     * @param null|array<array-key, mixed>|bool|Closure|float|int|string|UnitEnum $expected
     * @return $this
     */
    public function whereContains(string $key, array|bool|Closure|float|int|string|UnitEnum|null $expected): static
    {
        $props = $this->prop();
        $path = $this->dotPath($key);
        $expected = enum_value($expected);
        $predicate = $expected instanceof Closure ? $expected : null;

        if (is_array($expected)) {
            $this->ensureSorted($expected);
            $predicate = function (mixed $candidate) use ($expected): bool {
                $this->ensureSorted($candidate);

                return $candidate === $expected;
            };
        }

        if (array_is_list($props) && ! Arr::has($props, $key)) {
            $matched = false;
            foreach ($props as $index => $record) {
                if (! is_array($record) || ! Arr::has($record, $key)) {
                    continue;
                }

                $this->interactsWith($index);
                if (! $matched) {
                    $value = Arr::get($record, $key);
                    $matched = $predicate !== null ? (bool) $predicate($value, $index) : $expected === $value;
                }
            }
        } else {
            $this->has($key);
            $actual = $this->prop($key);
            PHPUnit::assertIsArray($actual, "Property [{$path}] must be an array. Use where() for scalar values.");
            $matched = $predicate !== null ? array_any($actual, $predicate) : in_array($expected, $actual, true);
        }

        PHPUnit::assertTrue($matched, match (true) {
            $expected instanceof Closure => "Property [{$path}] does not contain a value matching the predicate.",
            is_array($expected) => "Property [{$path}] does not contain the expected array as a single element.",
            default => sprintf('Property [%s] does not contain [%s].', $path, var_export($expected, true)),
        });

        return $this;
    }

    /**
     * Ensure that all properties are sorted the same way, recursively.
     */
    protected function ensureSorted(mixed &$value): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as &$item) {
            $this->ensureSorted($item);
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
    }

    /**
     * Compose the absolute "dot" path to the given key.
     */
    abstract protected function dotPath(string $key = ''): string;

    abstract protected function interactsWith(string|int $key): void;

    /**
     * Ensure that the given prop exists.
     *
     * @return $this
     */
    abstract public function has(string $key, int|Closure|null $length = null): static;

    /**
     * Retrieve a prop within the current scope using "dot" notation.
     */
    abstract protected function prop(?string $key = null): mixed;
}
