<?php

declare(strict_types=1);

namespace Hypervel\Testing\Fluent\Concerns;

use ArgumentCountError;
use Closure;
use Hypervel\Support\Arr;
use PHPUnit\Framework\Assert as PHPUnit;

use function count;
use function func_num_args;
use function implode;
use function is_string;
use function sprintf;
use function trim;

trait Has
{
    /** @return $this */
    public function count(int $length): static
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError('Use has() to check the size of a property.');
        }

        $path = $this->dotPath();
        PHPUnit::assertCount(
            $length,
            $this->prop(),
            $path === '' ? 'Root level does not have the expected size.' : "Property [{$path}] does not have the expected size."
        );

        return $this;
    }

    /**
     * Assert that the prop size is between a given minimum and maximum.
     *
     * @return $this
     */
    public function countBetween(int $min, int $max): static
    {
        $path = $this->dotPath();

        $count = count($this->prop());

        PHPUnit::assertGreaterThanOrEqual(
            $min,
            $count,
            $path !== ''
                ? sprintf('Property [%s] size is not greater than or equal to [%s].', $path, $min)
                : sprintf('Root level size is not greater than or equal to [%s].', $min)
        );

        PHPUnit::assertLessThanOrEqual(
            $max,
            $count,
            $path !== ''
                ? sprintf('Property [%s] size is not less than or equal to [%s].', $path, $max)
                : sprintf('Root level size is not less than or equal to [%s].', $max)
        );

        return $this;
    }

    /** @return $this */
    public function has(string $key, int|Closure|null $length = null): static
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError("Check the size and item separately with has('users', 3)->has('users.0', ...).");
        }

        $path = $this->dotPath($key);
        PHPUnit::assertTrue(Arr::has($this->prop(), $key), "Property [{$path}] does not exist.");
        $this->interactsWith($key);

        if ($length instanceof Closure) {
            return $this->scope($key, $length);
        }

        if ($length !== null) {
            $value = $this->prop($key);
            PHPUnit::assertIsArray($value, "Property [{$path}] must be an array or object.");
            PHPUnit::assertCount($length, $value, "Property [{$path}] does not have the expected size.");
        }

        return $this;
    }

    /**
     * @param list<string> $keys
     * @return $this
     */
    public function hasAny(array $keys): static
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError('Pass one array to hasAny().');
        }

        PHPUnit::assertNotEmpty($keys, 'Pass at least one property to hasAny().');

        $found = false;
        foreach ($keys as $key) {
            if (! is_string($key) || trim($key) === '') {
                PHPUnit::fail('Pass nonblank property names to hasAny().');
            }

            if (Arr::has($this->prop(), $key)) {
                $this->interactsWith($key);
                $found = true;
            }
        }

        PHPUnit::assertTrue($found, sprintf('None of properties [%s] exist.', implode(', ', $keys)));

        return $this;
    }

    /**
     * Assert that the given prop does not exist.
     *
     * @return $this
     */
    public function missing(string $key): static
    {
        PHPUnit::assertNotTrue(
            Arr::has($this->prop(), $key),
            sprintf('Property [%s] was found while it was expected to be missing.', $this->dotPath($key))
        );

        return $this;
    }

    /**
     * Compose the absolute "dot" path to the given key.
     */
    abstract protected function dotPath(string $key = ''): string;

    /**
     * Mark the property as interacted.
     */
    abstract protected function interactsWith(string|int $key): void;

    /**
     * Retrieve a prop within the current scope using "dot" notation.
     */
    abstract protected function prop(?string $key = null): mixed;

    /**
     * Instantiate a new "scope" at the path of the given key.
     *
     * @return $this
     */
    abstract protected function scope(string|int $key, Closure $callback): static;
}
