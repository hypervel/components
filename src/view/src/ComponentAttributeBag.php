<?php

declare(strict_types=1);

namespace Hypervel\View;

use ArrayAccess;
use ArrayIterator;
use BackedEnum;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\CanBeEscapedWhenCastToString;
use Hypervel\Contracts\Support\DeferringDisplayableValue;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\InteractsWithData;
use Hypervel\Support\Traits\Macroable;
use IteratorAggregate;
use JsonSerializable;
use Stringable;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_unique;
use function implode;
use function is_bool;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function str_replace;
use function str_starts_with;
use function trim;

/**
 * @implements Arrayable<array<string, mixed>>
 * @implements ArrayAccess<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 */
class ComponentAttributeBag implements Arrayable, ArrayAccess, IteratorAggregate, JsonSerializable, Htmlable, Stringable
{
    use Conditionable;
    use InteractsWithData;
    use Macroable;

    /**
     * The raw array of attributes.
     *
     * @var array<string, mixed>
     */
    protected array $attributes = [];

    /**
     * Create a new component attribute bag instance.
     *
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->setAttributes($attributes);
    }

    /**
     * Get all the attribute values.
     */
    public function all(mixed $keys = null): array
    {
        if (is_null($keys)) {
            return $this->attributes;
        }

        return $this->only($keys)->toArray();
    }

    /**
     * Get the first attribute's value.
     */
    public function first(mixed $default = null): mixed
    {
        return $this->getIterator()->current() ?? value($default);
    }

    /**
     * Get a given attribute from the attribute array.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? value($default);
    }

    /**
     * Retrieve data from the instance.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    protected function data(?string $key = null, mixed $default = null): mixed
    {
        if (is_null($key)) {
            return $this->attributes;
        }

        return $this->get($key, $default);
    }

    /**
     * Only include the given attribute from the attribute array.
     */
    public function only(mixed $keys): static
    {
        if (is_null($keys)) {
            $values = $this->attributes;
        } else {
            $keys = Arr::wrap($keys);

            $values = Arr::only($this->attributes, $keys);
        }

        return new static($values);
    }

    /**
     * Exclude the given attribute from the attribute array.
     */
    public function except(mixed $keys): static
    {
        if (is_null($keys)) {
            $values = $this->attributes;
        } else {
            $keys = Arr::wrap($keys);

            $values = Arr::except($this->attributes, $keys);
        }

        return new static($values);
    }

    /**
     * Filter the attributes, returning a bag of attributes that pass the filter.
     */
    public function filter(callable $callback): static
    {
        return new static((new Collection($this->attributes))->filter($callback)->all());
    }

    /**
     * Return a bag of attributes that have keys starting with the given value / pattern.
     *
     * @param string|string[] $needles
     */
    public function whereStartsWith(string|array $needles): static
    {
        return $this->filter(function ($value, $key) use ($needles) {
            return Str::startsWith($key, $needles);
        });
    }

    /**
     * Return a bag of attributes with keys that do not start with the given value / pattern.
     *
     * @param string|string[] $needles
     */
    public function whereDoesntStartWith(string|array $needles): static
    {
        return $this->filter(function ($value, $key) use ($needles) {
            return ! Str::startsWith($key, $needles);
        });
    }

    /**
     * Return a bag of attributes that have keys starting with the given value / pattern.
     *
     * @param string|string[] $needles
     */
    public function thatStartWith(string|array $needles): static
    {
        return $this->whereStartsWith($needles);
    }

    /**
     * Only include the given attribute from the attribute array.
     */
    public function onlyProps(mixed $keys): static
    {
        return $this->only(static::extractPropNames($keys));
    }

    /**
     * Exclude the given attribute from the attribute array.
     */
    public function exceptProps(mixed $keys): static
    {
        return $this->except(static::extractPropNames($keys));
    }

    /**
     * Conditionally merge classes into the attribute bag.
     */
    public function class(mixed $classList): static
    {
        $classList = Arr::wrap($classList);

        return $this->merge(['class' => Arr::toCssClasses($classList)]);
    }

    /**
     * Conditionally merge styles into the attribute bag.
     */
    public function style(mixed $styleList): static
    {
        $styleList = Arr::wrap($styleList);

        return $this->merge(['style' => Arr::toCssStyles($styleList)]);
    }

    /**
     * Merge additional attributes / values into the attribute bag.
     *
     * @param array<string, mixed> $attributeDefaults
     */
    public function merge(array $attributeDefaults = [], bool $escape = true): static
    {
        $attributeDefaults = array_map(function ($value) use ($escape) {
            return $this->shouldEscapeAttributeValue($escape, $value)
                ? e($value)
                : $value;
        }, $attributeDefaults);

        $appendableAttributes = $nonAppendableAttributes = [];

        foreach ($this->attributes as $key => $value) {
            $appendable = ($attributeDefaults[$key] ?? null) instanceof AppendableAttributeValue;

            if ($key !== 'class' && $key !== 'style' && ! $appendable) {
                $nonAppendableAttributes[$key] = $value;

                continue;
            }

            $defaultsValue = $appendable
                ? $this->resolveAppendableAttributeDefault($attributeDefaults, $key, $escape)
                : ($attributeDefaults[$key] ?? '');

            $value = $this->escapeObjectAttributeValue($value);
            $defaultsValue = $this->escapeObjectAttributeValue($defaultsValue);

            if ($key === 'style') {
                $value = Str::finish($value, ';');

                if (is_string($defaultsValue) && $defaultsValue !== '') {
                    $defaultsValue = Str::finish($defaultsValue, ';');
                }
            }

            $appendableAttributes[$key] = implode(' ', array_unique(array_filter([$defaultsValue, $value])));
        }

        // Present attributes already include their resolved default, so resolve only the missing ones once.
        foreach ($attributeDefaults as $key => $value) {
            if ($value instanceof AppendableAttributeValue && ! array_key_exists($key, $appendableAttributes)) {
                $attributeDefaults[$key] = $this->resolveAppendableAttributeDefault($attributeDefaults, $key, $escape);
            }
        }

        return new static(array_merge($attributeDefaults, $appendableAttributes, $nonAppendableAttributes));
    }

    /**
     * Determine if the specific attribute value should be escaped.
     */
    protected function shouldEscapeAttributeValue(bool $escape, mixed $value): bool
    {
        return $escape
            && ! is_object($value)
            && ! is_null($value)
            && ! is_bool($value);
    }

    /**
     * Escape the given attribute value if it is an object that is not already HTML.
     */
    protected function escapeObjectAttributeValue(mixed $value): mixed
    {
        if (! is_object($value) || $value instanceof Htmlable) {
            return $value;
        }

        if ($value instanceof CanBeEscapedWhenCastToString && $value instanceof Stringable) {
            return (string) (clone $value)->escapeWhenCastingToString();
        }

        if ($value instanceof Stringable || $value instanceof BackedEnum || $value instanceof DeferringDisplayableValue) {
            return e($value);
        }

        return $value;
    }

    /**
     * Create a new appendable attribute value.
     */
    public function prepends(mixed $value): AppendableAttributeValue
    {
        return new AppendableAttributeValue($value);
    }

    /**
     * Resolve an appendable attribute value default value.
     *
     * @param array<string, mixed> $attributeDefaults
     */
    protected function resolveAppendableAttributeDefault(array $attributeDefaults, string $key, bool $escape): mixed
    {
        if ($this->shouldEscapeAttributeValue($escape, $value = $attributeDefaults[$key]->value)) {
            $value = e($value);
        }

        return $value;
    }

    /**
     * Determine if the attribute bag is empty.
     */
    public function isEmpty(): bool
    {
        return trim((string) $this) === '';
    }

    /**
     * Determine if the attribute bag is not empty.
     */
    public function isNotEmpty(): bool
    {
        return ! $this->isEmpty();
    }

    /**
     * Get all of the raw attributes.
     *
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * Set the underlying attributes.
     *
     * @param array<string, mixed> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        if (isset($attributes['attributes'])
            && $attributes['attributes'] instanceof self) {
            $parentBag = $attributes['attributes'];

            unset($attributes['attributes']);

            $attributes = $parentBag->merge($attributes, escape: false)->getAttributes();
        }

        $this->attributes = $attributes;
    }

    /**
     * Extract "prop" names from given keys.
     *
     * @param array<array-key, mixed> $keys
     * @return list<string>
     */
    public static function extractPropNames(array $keys): array
    {
        $props = [];

        foreach ($keys as $key => $default) {
            $key = is_numeric($key) ? $default : $key;

            $props[] = $key;
            $props[] = Str::kebab($key);
        }

        return $props;
    }

    /**
     * Get content as a string of HTML.
     */
    public function toHtml(): string
    {
        return (string) $this;
    }

    /**
     * Merge additional attributes / values into the attribute bag.
     *
     * @param array<string, mixed> $attributeDefaults
     */
    public function __invoke(array $attributeDefaults = []): HtmlString
    {
        return new HtmlString((string) $this->merge($attributeDefaults));
    }

    /**
     * Determine if the given offset exists.
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->attributes[$offset]);
    }

    /**
     * Get the value at the given offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * Set the value at a given offset.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        // @phpstan-ignore offsetAccess.invalidOffset (an attribute is not appended to)
        $this->attributes[$offset] = $value;
    }

    /**
     * Remove the value at the given offset.
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->attributes[$offset]);
    }

    /**
     * Get an iterator for the items.
     *
     * @return ArrayIterator<string, mixed>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->attributes);
    }

    /**
     * Convert the object into a JSON serializable form.
     */
    public function jsonSerialize(): mixed
    {
        return $this->attributes;
    }

    /**
     * Get all the attribute values.
     */
    public function toArray(): array
    {
        return $this->all();
    }

    /**
     * Implode the attributes into a single HTML ready string.
     */
    public function __toString(): string
    {
        $string = '';

        foreach ($this->attributes as $key => $value) {
            if ($value === false || is_null($value)) {
                continue;
            }

            if ($value === true) {
                $value = $key === 'x-data' || str_starts_with($key, 'wire:') ? '' : $key;
            }

            $value = $this->escapeObjectAttributeValue($value);

            $string .= ' ' . $key . '="' . str_replace('"', '\"', trim((string) $value)) . '"';
        }

        return trim($string);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
