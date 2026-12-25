<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ArrayIterator;
use Hypervel\Contracts\Support\ValidatedData;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Traits\Dumpable;
use Hypervel\Support\Traits\InteractsWithData;
use Traversable;

use function array_keys;
use function array_merge;
use function func_get_args;
use function is_array;
use function is_int;
use function is_null;
use function reset;

class ValidatedInput implements ValidatedData
{
    use Dumpable;
    use InteractsWithData;

    /**
     * Create a new validated input container.
     *
     * @param array<array-key, mixed> $input the underlying input
     */
    public function __construct(
        protected array $input
    ) {
    }

    /**
     * Merge the validated input with the given array of additional data.
     *
     * @param array<array-key, mixed> $items
     */
    public function merge(array $items): static
    {
        return new static(array_merge($this->all(), $items));
    }

    /**
     * Get the raw, underlying input array.
     */
    public function all(mixed $keys = null): array
    {
        if ($keys === null) {
            return $this->input;
        }

        $input = [];

        foreach (is_array($keys) ? $keys : func_get_args() as $key) {
            Arr::set($input, $key, Arr::get($this->input, $key));
        }

        // @phpstan-ignore return.type (a null key copies the entire input array)
        return $input;
    }

    /**
     * Retrieve data from the instance.
     */
    protected function data(?string $key = null, mixed $default = null): mixed
    {
        return $this->input($key, $default);
    }

    /**
     * Get the keys for all of the input.
     *
     * @return list<array-key>
     */
    public function keys(): array
    {
        return array_keys($this->input());
    }

    /**
     * Retrieve an input item from the validated inputs.
     */
    public function input(?string $key = null, mixed $default = null): mixed
    {
        return data_get(
            $this->all(),
            $key,
            $default
        );
    }

    /**
     * Retrieve a file from the validated inputs.
     */
    public function file(string $key, mixed $default = null): mixed
    {
        $value = $this->input($key, $default);

        return $value instanceof UploadedFile ? $value : $default;
    }

    /**
     * Dump the items.
     *
     * @return $this
     */
    public function dump(mixed ...$keys): static
    {
        // Preserve array key lists, including calls using the named keys argument.
        $firstArgument = reset($keys);
        $keys = is_array($firstArgument) ? $firstArgument : $keys;

        dump($keys !== [] ? $this->only($keys) : $this->all());

        return $this;
    }

    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        return $this->all();
    }

    /**
     * Dynamically access input data.
     */
    public function __get(string $name): mixed
    {
        return $this->input($name);
    }

    /**
     * Dynamically set input data.
     */
    public function __set(string $name, mixed $value): void
    {
        $this->input[$name] = $value;
    }

    /**
     * Determine if an input item is set.
     */
    public function __isset(string $name): bool
    {
        return $this->exists($name);
    }

    /**
     * Remove an input item.
     */
    public function __unset(string $name): void
    {
        unset($this->input[$name]);
    }

    /**
     * Determine if an item exists at an offset.
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->exists(is_int($offset) ? (string) $offset : $offset);
    }

    /**
     * Get an item at a given offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->input(is_int($offset) ? (string) $offset : $offset);
    }

    /**
     * Set the item at a given offset.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (is_null($offset)) {
            $this->input[] = $value;
        } else {
            $this->input[$offset] = $value;
        }
    }

    /**
     * Unset the item at a given offset.
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->input[$offset]);
    }

    /**
     * Get an iterator for the input.
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->input);
    }
}
