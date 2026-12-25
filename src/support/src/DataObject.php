<?php

declare(strict_types=1);

namespace Hypervel\Support;

use BackedEnum;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Http\CastsRequestInput;
use Hypervel\Contracts\Http\RequestCastable;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Support\DataObjects\KeyMapper;
use Hypervel\Support\DataObjects\MapKey;
use Hypervel\Support\DataObjects\MapKeys;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Http\DataObjectRequestCast;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Stringable as BaseStringable;

use function array_combine;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_unshift;
use function count;
use function date_default_timezone_get;
use function enum_exists;
use function filter_var;
use function get_debug_type;
use function in_array;
use function is_a;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;
use function sprintf;
use function var_export;

/**
 * @phpstan-type PropertyRecipe<TKind, TTarget> array{
 *     name: string,
 *     input: string,
 *     output: string,
 *     kind: TKind,
 *     target: TTarget,
 *     allowsNull: bool,
 *     hasDefault: bool
 * }
 * @phpstan-type Recipe PropertyRecipe<self::KIND_ENUM, class-string<BackedEnum>>
 *     |PropertyRecipe<self::KIND_DATA_OBJECT, class-string<self>>
 *     |PropertyRecipe<self::KIND_DATE, class-string<DateTimeInterface>>
 *     |PropertyRecipe<self::KIND_PASSTHROUGH|self::KIND_ARRAY|self::KIND_BOOLEAN|self::KIND_FLOAT|self::KIND_INTEGER|self::KIND_STRING, null>
 *
 * @implements Arrayable<array<string, mixed>>
 */
abstract class DataObject implements Arrayable, Jsonable, JsonSerializable, RequestCastable, Transient
{
    private const int KIND_PASSTHROUGH = 0;

    private const int KIND_ARRAY = 1;

    private const int KIND_BOOLEAN = 2;

    private const int KIND_FLOAT = 3;

    private const int KIND_INTEGER = 4;

    private const int KIND_STRING = 5;

    private const int KIND_ENUM = 6;

    private const int KIND_DATA_OBJECT = 7;

    private const int KIND_DATE = 8;

    /**
     * The kinds whose values need no normalization for array output.
     */
    private const array SCALAR_KINDS = [
        self::KIND_BOOLEAN,
        self::KIND_FLOAT,
        self::KIND_INTEGER,
        self::KIND_STRING,
    ];

    /**
     * The compiled construction recipes.
     *
     * @var array<class-string, list<Recipe>>
     */
    private static array $recipes = [];

    /**
     * The compiled classes that map at least one input key.
     *
     * @var array<class-string, true>
     */
    private static array $mapsInputKeys = [];

    /**
     * The compiled array output plans.
     *
     * @var array<class-string, array{size: null|int, detachable: null|int, last: null|string, normalize: list<string>, keys: null|list<string>, map: array<string, string>}>
     */
    private static array $outputs = [];

    /**
     * Create a new data object from the given values.
     *
     * @param array<array-key, mixed> $data
     */
    public static function from(array $data): static
    {
        $class = static::class;
        // The recipe lookup is inlined to keep a method call off the hot path.
        $recipe = self::$recipes[$class] ??= self::compileRecipe($class);
        $arguments = [];

        // Classes that map input keys use their own loop so classes without
        // mapping keep an unchanged hot path. A present mapped key wins, and the
        // property name remains accepted otherwise, matching Hypervel Data.
        if (isset(self::$mapsInputKeys[$class])) {
            foreach ($recipe as $property) {
                $key = $property['input'];

                if (isset($data[$key])) {
                    // Values that already have the declared type skip the conversion call.
                    $value = $data[$key];
                    $arguments[$property['name']] = match ($property['kind']) {
                        self::KIND_PASSTHROUGH => $value,
                        self::KIND_ARRAY => is_array($value) ? $value : self::convert($value, $property, $class),
                        self::KIND_BOOLEAN => is_bool($value) ? $value : self::convert($value, $property, $class),
                        self::KIND_FLOAT => is_float($value) ? $value : self::convert($value, $property, $class),
                        self::KIND_INTEGER => is_int($value) ? $value : self::convert($value, $property, $class),
                        self::KIND_STRING => is_string($value) ? $value : self::convert($value, $property, $class),
                        default => self::convert($value, $property, $class),
                    };

                    continue;
                }

                $name = $property['name'];

                if (array_key_exists($key, $data)) {
                    $arguments[$name] = null;

                    continue;
                }

                if (isset($data[$name])) {
                    $arguments[$name] = self::convert($data[$name], $property, $class);

                    continue;
                }

                if (array_key_exists($name, $data)) {
                    $arguments[$name] = null;

                    continue;
                }

                if ($property['hasDefault']) {
                    continue;
                }

                if ($property['allowsNull']) {
                    $arguments[$name] = null;

                    continue;
                }

                throw new InvalidArgumentException(sprintf(
                    'Cannot create %s: required property %s is missing.',
                    $class,
                    self::describeProperty($property),
                ));
            }

            return new static(...$arguments);
        }

        foreach ($recipe as $property) {
            $name = $property['name'];

            if (isset($data[$name])) {
                // Values that already have the declared type skip the conversion call.
                $value = $data[$name];
                $arguments[$name] = match ($property['kind']) {
                    self::KIND_PASSTHROUGH => $value,
                    self::KIND_ARRAY => is_array($value) ? $value : self::convert($value, $property, $class),
                    self::KIND_BOOLEAN => is_bool($value) ? $value : self::convert($value, $property, $class),
                    self::KIND_FLOAT => is_float($value) ? $value : self::convert($value, $property, $class),
                    self::KIND_INTEGER => is_int($value) ? $value : self::convert($value, $property, $class),
                    self::KIND_STRING => is_string($value) ? $value : self::convert($value, $property, $class),
                    default => self::convert($value, $property, $class),
                };

                continue;
            }

            if (array_key_exists($name, $data)) {
                $arguments[$name] = null;

                continue;
            }

            if ($property['hasDefault']) {
                continue;
            }

            if ($property['allowsNull']) {
                $arguments[$name] = null;

                continue;
            }

            throw new InvalidArgumentException(sprintf(
                'Cannot create %s: required property %s is missing.',
                $class,
                self::describeProperty($property),
            ));
        }

        return new static(...$arguments);
    }

    /**
     * Get the caster to use for validated request input.
     *
     * @param string[] $arguments
     */
    public static function castRequestUsing(array $arguments): CastsRequestInput
    {
        if ($arguments !== []) {
            throw new InvalidArgumentException(
                'Data object request cast [' . static::class . '] does not accept arguments.',
            );
        }

        return new DataObjectRequestCast(static::class);
    }

    /**
     * Convert the data object to an array.
     */
    public function toArray(): array
    {
        $result = (array) $this;
        $output = self::$outputs[static::class] ??= self::compileOutput(static::class);

        // Dynamic and unset properties change the cast, so its size is checked on every call.
        if (count($result) !== $output['size']) {
            // A mutable instance can lose a property and gain a dynamic one, keeping its
            // size; dynamic properties always come last, so the last key reveals them.
            if (count($result) !== $output['detachable'] || array_key_last($result) !== $output['last']) {
                $values = $result;
                $result = [];

                foreach ($output['map'] as $name => $key) {
                    $value = $values[$name];
                    $result[$key] = ! is_array($value) && ! is_object($value) ? $value : self::normalize($value);
                }

                return $result;
            }

            // Mutable properties may be bound by reference, and writes below must not reach the object.
            $result = self::detach(...$result);
        }

        foreach ($output['normalize'] as $name) {
            $value = $result[$name];

            if (is_array($value) || is_object($value)) {
                $result[$name] = self::normalize($value);
            }
        }

        return $output['keys'] === null
            ? $result
            : array_combine($output['keys'], $result);
    }

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Convert the data object to JSON.
     *
     * @throws JsonException
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * Compile the construction recipe for the given class.
     *
     * Classes that map any input key are also recorded so from() can select their loop.
     *
     * @param class-string $class
     * @return list<Recipe>
     */
    private static function compileRecipe(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $parameters = $reflection->getConstructor()?->getParameters() ?? [];
        [$inputMapper, $outputMapper] = self::classKeyMappers($reflection);
        $recipe = [];
        $mapsInputKeys = false;
        $promoted = [];
        $inputOwners = [];
        $outputOwners = [];

        foreach ($parameters as $parameter) {
            $name = $parameter->getName();

            if (! $parameter->isPromoted()
                || ! $parameter->getDeclaringClass()?->getProperty($name)->isPublic()) {
                throw new LogicException(sprintf(
                    '%s constructor parameter [%s] must be a public promoted property.',
                    $class,
                    $name,
                ));
            }

            $kind = self::KIND_PASSTHROUGH;
            $target = null;
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && $type->isBuiltin()) {
                $kind = match ($type->getName()) {
                    'array' => self::KIND_ARRAY,
                    'bool' => self::KIND_BOOLEAN,
                    'float' => self::KIND_FLOAT,
                    'int' => self::KIND_INTEGER,
                    'string' => self::KIND_STRING,
                    default => self::KIND_PASSTHROUGH,
                };
            } elseif (($namedTarget = Reflector::getParameterClassName($parameter)) !== null) {
                if (enum_exists($namedTarget) && is_a($namedTarget, BackedEnum::class, true)) {
                    $kind = self::KIND_ENUM;
                    $target = $namedTarget;
                } elseif (is_a($namedTarget, self::class, true)) {
                    $kind = self::KIND_DATA_OBJECT;
                    $target = $namedTarget;
                } elseif (is_a($namedTarget, DateTimeInterface::class, true)) {
                    $kind = self::KIND_DATE;
                    $target = $namedTarget;
                }
            }

            $keys = ($parameter->getAttributes(MapKey::class)[0] ?? null)?->newInstance();
            $input = $keys->input ?? $keys->key ?? $inputMapper?->map($name) ?? $name;
            $output = $keys->output ?? $keys->key ?? $outputMapper?->map($name) ?? $name;

            if ($input === '' || $output === '') {
                throw new LogicException(sprintf('%s property [%s] is mapped to an empty key.', $class, $name));
            }

            self::claimKey($inputOwners, $input, $name, $class, 'input');
            self::claimKey($outputOwners, $output, $name, $class, 'output');

            if ($input !== $name) {
                self::claimKey($inputOwners, $name, $name, $class, 'input');
                $mapsInputKeys = true;
            }

            $recipe[] = [
                'name' => $name,
                'input' => $input,
                'output' => $output,
                'kind' => $kind,
                'target' => $target,
                'allowsNull' => $parameter->allowsNull(),
                'hasDefault' => $parameter->isDefaultValueAvailable(),
            ];
            $promoted[$name] = true;
        }

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && ! isset($promoted[$property->getName()])) {
                throw new LogicException(sprintf(
                    '%s public property [%s] must be promoted by its constructor.',
                    $class,
                    $property->getName(),
                ));
            }
        }

        if ($mapsInputKeys) {
            self::$mapsInputKeys[$class] = true;
        }

        // @phpstan-ignore return.type (PHPStan loses the pairing between each kind and its target in the shared array literal)
        return $recipe;
    }

    /**
     * Compile the array output plan for the given class.
     *
     * The array cast of an instance already holds scalar properties in their
     * final form, so toArray() only normalizes the remaining properties and
     * renames the keys in one pass. That requires the cast to contain exactly
     * the compiled properties in constructor order, which is decided here from
     * the class declaration; other classes copy each value into a new array.
     *
     * The cast keeps any live reference to a property, so writing to it would
     * write through to the object. Readonly properties can never be bound by
     * reference; a cast holding mutable properties is detached first.
     *
     * @param class-string $class
     * @return array{size: null|int, detachable: null|int, last: null|string, normalize: list<string>, keys: null|list<string>, map: array<string, string>}
     */
    private static function compileOutput(string $class): array
    {
        $names = [];
        $keys = [];
        $normalize = [];

        foreach (self::$recipes[$class] ??= self::compileRecipe($class) as $property) {
            $names[] = $property['name'];
            $keys[] = $property['output'];

            if (! in_array($property['kind'], self::SCALAR_KINDS, true)) {
                $normalize[] = $property['name'];
            }
        }

        $readonly = true;
        $usable = self::castProperties($class, $readonly) === $names;

        return [
            'size' => $usable && $readonly ? count($names) : null,
            'detachable' => $usable && ! $readonly ? count($names) : null,
            'last' => $names === [] ? null : $names[count($names) - 1],
            'normalize' => $normalize,
            'keys' => $keys === $names ? null : $keys,
            'map' => array_combine($names, $keys),
        ];
    }

    /**
     * Get the property names an array cast of the class yields, in order.
     *
     * Returns null when the class or an ancestor declares non-public state,
     * since such a property joins the cast whenever it is initialized. The
     * flag is cleared when any property is not readonly.
     *
     * @param class-string $class
     * @return null|list<string>
     */
    private static function castProperties(string $class, bool &$readonly): ?array
    {
        $lineage = [];

        for ($reflection = new ReflectionClass($class); $reflection !== false; $reflection = $reflection->getParentClass()) {
            array_unshift($lineage, $reflection);
        }

        $names = [];

        // Property slots are laid out from the root ancestor down, and a redeclared property keeps its slot.
        foreach ($lineage as $reflection) {
            foreach ($reflection->getProperties() as $property) {
                if ($property->isStatic() || $property->isVirtual()) {
                    continue;
                }

                if (! $property->isPublic()) {
                    return null;
                }

                $readonly = $readonly && $property->isReadOnly();
                $names[$property->getName()] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Copy the given values into a new array.
     *
     * Arguments are received by value, so the copy holds no reference to a property.
     *
     * @return array<array-key, mixed>
     */
    private static function detach(mixed ...$values): array
    {
        return $values;
    }

    /**
     * Get the input and output key mappers that apply to the given class.
     *
     * The nearest class declaring MapKeys wins; a direction it leaves null keeps property names.
     *
     * @param ReflectionClass<object> $reflection
     * @return array{0: null|KeyMapper, 1: null|KeyMapper}
     */
    private static function classKeyMappers(ReflectionClass $reflection): array
    {
        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            $attribute = $current->getAttributes(MapKeys::class)[0] ?? null;

            if ($attribute === null) {
                continue;
            }

            $mapping = $attribute->newInstance();

            return [
                $mapping->input ?? $mapping->keys,
                $mapping->output ?? $mapping->keys,
            ];
        }

        return [null, null];
    }

    /**
     * Claim an external key for one property, rejecting keys already owned by another.
     *
     * @param array<array-key, string> $owners
     * @param class-string $class
     */
    private static function claimKey(array &$owners, string $key, string $property, string $class, string $direction): void
    {
        $owner = $owners[$key] ?? null;

        if ($owner !== null && $owner !== $property) {
            throw new LogicException(sprintf(
                '%s properties [%s] and [%s] both use %s key [%s].',
                $class,
                $owner,
                $property,
                $direction,
                $key,
            ));
        }

        $owners[$key] = $property;
    }

    /**
     * Describe a property for an error message, including its mapped input key.
     *
     * @param Recipe $property
     */
    private static function describeProperty(array $property): string
    {
        return $property['input'] !== $property['name']
            ? sprintf('[%s] (input key [%s])', $property['name'], $property['input'])
            : sprintf('[%s]', $property['name']);
    }

    /**
     * Convert a supplied value according to its compiled property kind.
     *
     * @param Recipe $property
     * @param class-string $class
     */
    private static function convert(mixed $value, array $property, string $class): mixed
    {
        return match ($property['kind']) {
            self::KIND_ARRAY => is_array($value)
                ? $value
                : self::throwInvalidValue($class, $property, 'array', $value),
            self::KIND_BOOLEAN => self::convertBoolean($value)
                ?? self::throwInvalidValue($class, $property, 'bool', $value),
            self::KIND_FLOAT => self::convertFloat($value)
                ?? self::throwInvalidValue($class, $property, 'float', $value),
            self::KIND_INTEGER => self::convertInteger($value)
                ?? self::throwInvalidValue($class, $property, 'int', $value),
            self::KIND_STRING => self::convertString($value)
                ?? self::throwInvalidValue($class, $property, 'string', $value),
            self::KIND_ENUM => $value instanceof $property['target'] ? $value : enum_from($property['target'], $value),
            self::KIND_DATA_OBJECT => is_array($value) ? $property['target']::from($value) : $value,
            self::KIND_DATE => self::convertDate($value, $property['target']),
            default => $value,
        };
    }

    /**
     * Convert the given value to a boolean.
     */
    private static function convertBoolean(mixed $value): ?bool
    {
        return is_bool($value)
            ? $value
            : parse_boolean($value);
    }

    /**
     * Convert the given value to a float.
     */
    private static function convertFloat(mixed $value): ?float
    {
        if (is_float($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        return is_string($value)
            ? filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE)
            : null;
    }

    /**
     * Convert the given value to an integer.
     */
    private static function convertInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return Number::tryConvertFloatToInteger($value);
        }

        return is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            : null;
    }

    /**
     * Convert the given value to a string.
     */
    private static function convertString(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_scalar($value), $value instanceof BaseStringable => (string) $value,
            default => null,
        };
    }

    /**
     * Convert the given value to a date.
     *
     * @param class-string $target
     */
    private static function convertDate(mixed $value, string $target): mixed
    {
        if ($value instanceof $target) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            $date = $value;
        } elseif (is_int($value) || is_float($value)) {
            $date = Date::createFromTimestamp($value, date_default_timezone_get());
        } elseif (is_string($value)) {
            $date = Date::parse($value);
        } else {
            return $value;
        }

        if ($target === DateTimeInterface::class || $target === CarbonInterface::class) {
            return $value instanceof DateTimeInterface
                ? Date::instance($value)
                : $date;
        }

        if (is_a($target, CarbonInterface::class, true)) {
            return $target::instance($date);
        }

        return $target::createFromInterface($date);
    }

    /**
     * Throw an exception for a value that cannot be converted.
     *
     * @param class-string $class
     * @param Recipe $property
     */
    private static function throwInvalidValue(
        string $class,
        array $property,
        string $expected,
        mixed $value,
    ): never {
        $supplied = is_scalar($value) ? var_export($value, true) : get_debug_type($value);

        throw new InvalidArgumentException(sprintf(
            'Cannot create %s: property %s expects %s; received %s.',
            $class,
            self::describeProperty($property),
            $expected,
            $supplied,
        ));
    }

    /**
     * Normalize a value for array and JSON output.
     */
    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value) && ! is_object($value)) {
            return $value;
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = ! is_array($item) && ! is_object($item) ? $item : self::normalize($item);
            }

            return $normalized;
        }

        return match (true) {
            $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
            $value instanceof BackedEnum => $value->value,
            $value instanceof self => $value->toArray(),
            $value instanceof Arrayable => self::normalize($value->toArray()),
            default => $value,
        };
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$recipes = [];
        self::$mapsInputKeys = [];
        self::$outputs = [];
    }
}
