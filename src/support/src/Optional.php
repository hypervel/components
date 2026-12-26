<?php

declare(strict_types=1);

namespace Hypervel\Support;

use ArrayAccess;
use Hypervel\Support\Traits\Macroable;
use SensitiveParameter;

use function is_array;
use function is_object;

/**
 * @template TValue
 *
 * @implements ArrayAccess<array-key, mixed>
 */
class Optional implements ArrayAccess
{
    use Macroable {
        __call as macroCall;
    }

    /**
     * Create a new optional instance.
     *
     * @param TValue $value
     */
    public function __construct(
        protected mixed $value,
    ) {
    }

    /**
     * Dynamically access a property on the underlying object.
     */
    public function __get(string $key): mixed
    {
        if (is_object($this->value)) {
            return $this->value->{$key} ?? null;
        }

        return null;
    }

    /**
     * Dynamically check a property exists on the underlying object.
     */
    public function __isset(mixed $name): bool
    {
        if (is_object($this->value)) {
            return isset($this->value->{$name});
        }

        if (is_array($this->value)) {
            return isset($this->value[$name]);
        }

        return false;
    }

    /**
     * Determine if an item exists at an offset.
     */
    public function offsetExists(mixed $offset): bool
    {
        return Arr::accessible($this->value) && Arr::exists($this->value, $offset);
    }

    /**
     * Get an item at a given offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return Arr::get($this->value, $offset);
    }

    /**
     * Set the item at a given offset.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (Arr::accessible($this->value)) {
            // @phpstan-ignore offsetAccess.invalidOffset (a null offset appends to an ArrayAccess value)
            $this->value[$offset] = $value;
        }
    }

    /**
     * Unset the item at a given offset.
     */
    public function offsetUnset(mixed $offset): void
    {
        if (Arr::accessible($this->value)) {
            unset($this->value[$offset]);
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Dynamically pass a method to the underlying object.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (is_object($this->value)) {
            return $this->value->{$method}(...$parameters);
        }

        return null;
    }
}
