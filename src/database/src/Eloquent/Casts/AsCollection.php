<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Casts;

use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute;
use Hypervel\Database\Eloquent\JsonEncodingException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;
use JsonSerializable;
use Traversable;

use function array_values;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_callable;
use function is_null;
use function is_string;
use function iterator_to_array;
use function json_last_error_msg;

class AsCollection implements Castable
{
    /**
     * Get the caster class to use when casting from / to this cast target.
     *
     * @return CastsAttributes<Collection<array-key, mixed>, iterable<array-key, mixed>>
     */
    public static function castUsing(array $arguments): CastsAttributes
    {
        return new class($arguments) implements CastsAttributes, RequiresRetrievedAttribute {
            /**
             * @var array{0: string, 1: array{string, null|string}|string, ...<int, string>}
             */
            protected array $arguments;

            /**
             * Create a new collection cast instance.
             *
             * @param list<string> $arguments
             */
            public function __construct(array $arguments)
            {
                $this->arguments = array_values($arguments) + ['', ''];

                // Unlike upstream, the map is parsed here: Eloquent reuses the cast, so get() must not write to it.
                if (is_string($this->arguments[1]) && $this->arguments[1] !== '') {
                    $this->arguments[1] = Str::parseCallback($this->arguments[1]);
                }
            }

            /**
             * Transform the attribute from the underlying model values.
             *
             * @return null|Collection<array-key, mixed>
             *
             * @throws InvalidArgumentException
             */
            public function get(Model $model, string $key, mixed $value, array $attributes): ?Collection
            {
                if (! isset($attributes[$key])) {
                    return null;
                }

                $data = Json::decode($attributes[$key]);

                $collectionClass = empty($this->arguments[0]) ? Collection::class : $this->arguments[0];

                if (! is_a($collectionClass, Collection::class, true)) {
                    throw new InvalidArgumentException('The provided class must extend [' . Collection::class . '].');
                }

                if (! is_array($data)) {
                    return null;
                }

                $instance = new $collectionClass($data);

                if (! isset($this->arguments[1]) || ! $this->arguments[1]) {
                    return $instance;
                }

                if (is_callable($this->arguments[1])) {
                    return $instance->map($this->arguments[1]);
                }

                /** @var class-string $mapInto */
                $mapInto = $this->arguments[1][0];

                return $instance->mapInto($mapInto);
            }

            /**
             * Transform the attribute to its underlying model values.
             *
             * @return array<array-key, null|string>
             */
            public function set(Model $model, string $key, mixed $value, array $attributes): array
            {
                if (is_null($value) && in_array('nullable', $this->arguments, true)) {
                    return [$key => null];
                }

                // JSON encoding a plain Traversable such as a generator would discard its items.
                $encoded = Json::encode(
                    $value instanceof Traversable && ! $value instanceof JsonSerializable ? iterator_to_array($value) : $value
                );

                if ($encoded === false) {
                    throw JsonEncodingException::forAttribute($model, $key, json_last_error_msg());
                }

                return [$key => $encoded];
            }

            /**
             * Determine if the assigned object can be cached as the attribute value.
             */
            public function shouldCacheObject(Model $model, string $key, object $value): bool
            {
                $collectionClass = empty($this->arguments[0]) ? Collection::class : $this->arguments[0];

                if (! $value instanceof Collection || ! $value instanceof $collectionClass) {
                    return false;
                }

                if (! $this->arguments[1]) {
                    return true;
                }

                $map = $this->arguments[1];

                // A callable map's results cannot be checked, so the next read applies it instead.
                return ! is_callable($map) && $value->every(fn ($item) => $item instanceof $map[0]);
            }
        };
    }

    /**
     * Specify the type of object each item in the collection should be mapped to.
     *
     * @param array{class-string, string}|class-string $map
     */
    public static function of(array|string $map): string
    {
        return static::using('', $map);
    }

    /**
     * Specify the collection type for the cast.
     *
     * @param ''|class-string $class
     * @param null|array{class-string, string}|class-string $map
     */
    public static function using(string $class, array|string|null $map = null): string
    {
        if (is_array($map) && is_callable($map)) {
            $map = $map[0] . '@' . $map[1];
        }

        // @phpstan-ignore argument.type (callable pairs have been encoded and null gives an empty field)
        return static::class . ':' . implode(',', [$class, $map]);
    }

    /**
     * Specify that a null value assigned to the attribute should be persisted as a native SQL NULL instead of the JSON "null" literal.
     *
     * @param null|class-string $class
     * @param null|array{class-string, string}|class-string $map
     */
    public static function nullable(?string $class = null, array|string|null $map = null): string
    {
        if (is_array($map) && is_callable($map)) {
            $map = $map[0] . '@' . $map[1];
        }

        // @phpstan-ignore argument.type (callable pairs have been encoded and null gives an empty field)
        return static::class . ':' . implode(',', [$class, $map, 'nullable']);
    }
}
