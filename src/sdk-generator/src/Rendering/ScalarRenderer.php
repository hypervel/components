<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\ExternalMethod;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\TypeConfiguration;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ScalarConversion;
use Hypervel\SdkGenerator\Generation\ScalarConversionKind;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use InvalidArgumentException;
use Nette\PhpGenerator\Dumper;
use Nette\PhpGenerator\PhpNamespace;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use stdClass;

use function array_diff;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_a;

class ScalarRenderer
{
    /** @var array<string, true> */
    private array $helpers = [];

    /**
     * Render conversions in one artifact's import scope.
     */
    public function __construct(private readonly PhpNamespace $namespace, private readonly string $sdkNamespace, private readonly TypeConfiguration $types)
    {
    }

    /**
     * Return the wire helpers referenced by this artifact.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }

    /**
     * Emit a method body that hydrates a previously selected scalar conversion.
     */
    public function hydrate(ScalarConversion $conversion): string
    {
        return match ($conversion->kind) {
            ScalarConversionKind::Native => $this->native($conversion->kinds, false),
            ScalarConversionKind::Date => 'return ' . $this->wire($conversion->format === 'date' ? 'date' : 'dateTime') . '($value, $pointer);',
            ScalarConversionKind::Enum => $this->hydrateEnum($conversion),
            // @phpstan-ignore argument.type (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
            ScalarConversionKind::External => $this->hydrateExternal($conversion->node->external, $conversion->kinds, $conversion->node->composition->use->source->node->location),
        };
    }

    /**
     * Hydrate an explicitly mapped response value with no source schema.
     */
    public function hydrateMapping(string|ExternalTypeMapping $mapping, SourcePointer $location): string
    {
        return $mapping instanceof ExternalTypeMapping
            ? $this->hydrateExternal($mapping, null, $location)
            : $this->native((new TypeResolver)->mappedTypes($mapping, null, $location), false);
    }

    /**
     * Emit a method body that serializes a previously selected scalar conversion.
     */
    public function serialize(ScalarConversion $conversion): string
    {
        if ($conversion->kind === ScalarConversionKind::Native) {
            return $this->native($conversion->kinds, true);
        }

        $class = $conversion->kind === ScalarConversionKind::Enum
            ? $this->enumClass($conversion) : $conversion->type->native;
        $class = $this->import($class);

        if ($conversion->kind === ScalarConversionKind::Enum) {
            $body = "if (\$value instanceof {$class}) {\n    return \$value->value;\n}\n\n";

            // @phpstan-ignore property.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
            return $body . ($conversion->node->enum->mode === EnumMode::Open
                ? $this->native($conversion->kinds, true)
                : $this->failure('Expected enum value', true));
        }

        $body = "if (! \$value instanceof {$class}) {\n    " . $this->failure('Expected mapped object', true) . "\n}\n\n";

        if ($conversion->kind === ScalarConversionKind::Date) {
            return $body . 'return ' . $this->date($conversion, '$value') . ';';
        }

        /** @var ExternalTypeMapping $mapping Only an external conversion reaches this point. */
        $mapping = $conversion->node->external;
        $call = $mapping->staticSerializer
            ? $this->import($mapping->serializer->class) . '::' . $mapping->serializer->name . '($value)'
            : '$value->' . $mapping->serializer->name . '()';
        $return = $mapping->serializer->returnType();
        $directTypes = [];

        foreach ($conversion->kinds ?? ['null', 'boolean', 'number', 'string', 'object', 'array'] as $kind) {
            array_push($directTypes, ...match ($kind) {
                'null' => ['null'], 'boolean' => ['bool', 'true', 'false'],
                'integer', 'number' => ['int', 'float'], 'string' => ['string'], 'object' => [stdClass::class],
                'array' => in_array('object', $conversion->kinds ?? [], true) ? [] : ['array'],
                default => [],
            });
        }

        if (($result = $this->directResult($conversion, $mapping->serializer, $directTypes, call: $call)) !== null) {
            return $body . $result;
        }

        $body .= "\$value = {$call};\n\n";

        if (in_array('object', $conversion->kinds ?? [], true)) {
            if ($mapping->serializer->guarantees(stdClass::class)) {
                return $body . 'return $value;';
            }

            $arrayAllowed = in_array('array', $conversion->kinds, true);
            $arrayGuaranteed = $return instanceof ReflectionNamedType && $return->getName() === 'array' && ! $return->allowsNull();

            if ($arrayGuaranteed && ! $arrayAllowed) {
                return $body . 'return (object) $value;';
            }

            $condition = $arrayAllowed
                ? ($arrayGuaranteed ? '! array_is_list($value)' : 'is_array($value) && ! array_is_list($value)')
                : 'is_array($value)';

            if ($this->returnsOnly($mapping->serializer, $return, ['array', stdClass::class])) {
                return $body . "return {$condition} ? (object) \$value : \$value;";
            }

            if (in_array('array', $this->returnKinds($return), true)) {
                $body .= "if ({$condition}) {\n    return (object) \$value;\n}\n\n";
            }

            if (($result = $this->directResult($conversion, $mapping->serializer, $arrayAllowed ? [...$directTypes, 'array'] : $directTypes, arraysConverted: true)) !== null) {
                return $body . $result;
            }
        }

        if ($conversion->kinds === null) {
            $condition = $this->condition(array_values(array_intersect(
                ['null', 'boolean', 'number', 'string', 'object', 'array'],
                $this->returnKinds($return),
            )), $this->returnKinds($return));

            return $body . "if ({$condition}) {\n    return \$value;\n}\n\n"
                . $this->failure('Serializer returned a non-JSON value', true);
        }

        $possible = $this->returnKinds($return);
        $compatible = $possible;

        if (in_array('integer', $possible, true)) {
            $compatible[] = 'number';
        }

        if (in_array('number', $possible, true)) {
            $compatible[] = 'integer';
        }

        return $body . $this->native(array_values(array_intersect($conversion->kinds, $compatible)), true, $possible);
    }

    /**
     * Format a known date object with the definition's wire format.
     */
    public function date(ScalarConversion $conversion, string $value): string
    {
        $format = $conversion->format === 'date' ? $this->types->dateFormat : $this->types->dateTimeFormat;

        return $value . '->format(' . (new Dumper)->dump($format) . ')';
    }

    /**
     * Keep possible serializer kinds without mistaking an interface for a concrete object.
     *
     * @return list<string>
     */
    private function returnKinds(?ReflectionType $type): array
    {
        if ($type === null) {
            return ['null', 'boolean', 'integer', 'number', 'string', 'object', 'array'];
        }

        if ($type instanceof ReflectionUnionType) {
            $kinds = [];

            foreach ($type->getTypes() as $member) {
                array_push($kinds, ...$this->returnKinds($member));
            }

            return array_values(array_unique($kinds));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return ['object'];
        }

        /** @var ReflectionNamedType $type */
        $kinds = match ($type->getName()) {
            'mixed' => ['null', 'boolean', 'integer', 'number', 'string', 'object', 'array'],
            'null' => ['null'], 'bool', 'true', 'false' => ['boolean'], 'int' => ['integer'],
            'float' => ['number'], 'string' => ['string'], 'array' => ['array'],
            'iterable' => ['array', 'object'], 'callable' => ['string', 'array', 'object'],
            default => ['object'],
        };

        if ($type->allowsNull() && ! in_array('null', $kinds, true)) {
            $kinds[] = 'null';
        }

        return $kinds;
    }

    /**
     * Return proved native results without unreachable checks, retaining number conversion.
     *
     * @param list<string> $allowed
     */
    private function directResult(ScalarConversion $conversion, ExternalMethod $method, array $allowed, bool $arraysConverted = false, ?string $call = null): ?string
    {
        $return = $method->returnType();
        $converted = $arraysConverted && ! in_array('array', $allowed, true) ? ['array'] : [];

        if (! $this->returnsOnly($method, $return, [...$allowed, ...$converted])) {
            return null;
        }

        $body = '';
        $hasFloat = ! $this->returnsOnly($method, $return, [...array_diff($allowed, ['float']), ...$converted]);

        if ($hasFloat) {
            $invalid = '! is_finite($value)';

            if (in_array('integer', $conversion->kinds ?? [], true) && ! in_array('number', $conversion->kinds, true)) {
                $invalid .= ' || abs($value) > 9_007_199_254_740_991 || floor($value) !== $value';
            }

            $condition = $this->returnsOnly($method, $return, ['float', ...$converted])
                ? $invalid : "is_float(\$value) && ({$invalid})";
            $body .= "if ({$condition}) {\n    " . $this->failure('Invalid numeric serializer result', true) . "\n}\n\n";
        }

        if (! $arraysConverted && ! $this->returnsOnly($method, $return, array_values(array_diff($allowed, ['array'])))) {
            $condition = $this->returnsOnly($method, $return, ['array'])
                ? '! array_is_list($value)' : 'is_array($value) && ! array_is_list($value)';
            $body .= "if ({$condition}) {\n    " . $this->failure('Expected list from serializer', true) . "\n}\n\n";
        }

        $value = '$value';

        if (in_array('number', $conversion->kinds ?? [], true)
            && ! $this->returnsOnly($method, $return, [...array_diff($allowed, ['int']), ...$converted])) {
            $value = $this->returnsOnly($method, $return, ['int', ...$converted])
                ? '(float) $value' : 'is_int($value) ? (float) $value : $value';
        } elseif ($hasFloat && in_array('integer', $conversion->kinds ?? [], true)) {
            $value = $this->returnsOnly($method, $return, ['int', 'float', ...$converted])
                ? '(int) $value' : 'is_float($value) ? (int) $value : $value';
        }

        if ($call !== null) {
            if ($body === '' && $value === '$value') {
                return "return {$call};";
            }

            $body = "\$value = {$call};\n\n" . $body;
        }

        return $body . "return {$value};";
    }

    /**
     * Prove every native return alternative before omitting a generated value check.
     *
     * @param list<string> $allowed
     */
    private function returnsOnly(ExternalMethod $method, ?ReflectionType $type, array $allowed): bool
    {
        if ($type === null) {
            return false;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (! $this->returnsOnly($method, $member, $allowed)) {
                    return false;
                }
            }

            return true;
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->returnsOnly($method, $member, $allowed)) {
                    return true;
                }
            }

            return false;
        }

        /** @var ReflectionNamedType $type */
        if ($type->allowsNull() && ! in_array('null', $allowed, true)) {
            return false;
        }

        $name = $method->typeName($type);

        foreach ($allowed as $candidate) {
            if ($name === $candidate || (! $type->isBuiltin() && is_a($name, $candidate, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a backed enum after applying the shared wire integer or string rule.
     */
    private function hydrateEnum(ScalarConversion $conversion): string
    {
        $class = $this->import($this->enumClass($conversion));
        // @phpstan-ignore property.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
        $helper = $this->wire($conversion->node->enum->backingType === 'int' ? 'integer' : 'string');
        $body = "\$value = {$helper}(\$value, \$pointer);\n\n";

        // @phpstan-ignore property.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
        if ($conversion->node->enum->mode === EnumMode::Open) {
            return $body . "return {$class}::tryFrom(\$value) ?? \$value;";
        }

        return $body . "return {$class}::tryFrom(\$value) ?? throw " . $this->failureExpression('Unknown enum value', false) . ';';
    }

    /**
     * Select the enum class independently of sorted scalar alternatives.
     */
    private function enumClass(ScalarConversion $conversion): string
    {
        return array_values(array_diff(explode('|', $conversion->type->native), ['string', 'int']))[0];
    }

    /**
     * Check decoded values before calling a typed external factory.
     *
     * @param null|list<string> $kinds
     */
    private function hydrateExternal(ExternalTypeMapping $mapping, ?array $kinds, SourcePointer $location): string
    {
        $method = $mapping->hydrator;
        $parameter = $method->parameter()?->getType();
        $possible = $this->parameterKinds($parameter, $method);
        $guaranteed = $this->parameterKinds($parameter, $method, true);
        $argumentKinds = $kinds ?? ['null', 'boolean', 'integer', 'number', 'string', 'object', 'array'];
        $body = '';

        if ($kinds !== null && count($kinds) === 1) {
            $kind = $kinds[0];
            $body = '$value = ' . $this->wire($kind === 'array' ? 'list' : $kind) . "(\$value, \$pointer);\n\n";
        } elseif ($kinds !== null) {
            $condition = $this->condition($kinds);
            $body = "if (! ({$condition})) {\n    " . $this->failure('Unexpected wire kind', false) . "\n}\n\n";

            if (in_array('number', $kinds, true)) {
                $body .= "if (is_int(\$value)) {\n    \$value = (float) \$value;\n}\n\n";
            } elseif (in_array('integer', $kinds, true)) {
                $body .= "if (is_float(\$value)) {\n    \$value = (int) \$value;\n}\n\n";
            }
        }

        if (in_array('object', $kinds ?? [], true)
            && ! in_array('object', $possible, true) && in_array('array', $possible, true)) {
            if ($kinds === ['object']) {
                $body .= "\$value = get_object_vars(\$value);\n\n";
            } else {
                $object = $this->import(stdClass::class);
                $body .= "if (\$value instanceof {$object}) {\n    \$value = get_object_vars(\$value);\n}\n\n";
            }

            $argumentKinds = array_values(array_unique(array_map(static fn (string $kind): string => $kind === 'object' ? 'array' : $kind, $argumentKinds)));
        }

        if (array_intersect($argumentKinds, $possible) === []) {
            throw new GenerationException("Factory [{$method->class}::{$method->name}] accepts no decoded value for [{$location}]. Configure a compatible external mapping.");
        }

        $condition = $this->parameterCondition($parameter, $method);

        if ($kinds === null && $condition !== 'true') {
            $decoded = $this->condition($possible);
            $condition = "({$decoded}) && ({$condition})";
        }

        if (array_diff($argumentKinds, $guaranteed) !== []) {
            $body .= "if (! ({$condition})) {\n    " . $this->failure('Value is incompatible with the mapped factory', false) . "\n}\n\n";
        }

        $call = $this->import($method->class) . '::' . $method->name . '($value)';

        if ($method->guarantees($mapping->class)) {
            return $body . 'return ' . $call . ';';
        }

        $body .= '$result = ' . $call . ";\n\n";
        $class = $this->import($mapping->class);
        $body .= "if (! \$result instanceof {$class}) {\n    " . $this->failure('Factory returned an incompatible object', false) . "\n}\n\n";

        return $body . 'return $result;';
    }

    /**
     * Preserve native kinds while checking PHPDoc-only input constraints.
     *
     * @param null|list<string> $kinds
     * @param null|list<string> $possible
     */
    private function native(?array $kinds, bool $input, ?array $possible = null): string
    {
        if ($kinds === null) {
            return $this->unconstrained($input);
        }

        if (! $input && count($kinds) === 1 && $kinds !== ['null']) {
            return 'return ' . $this->wire($kinds[0] === 'array' ? 'list' : $kinds[0]) . '($value, $pointer);';
        }

        $body = '';

        foreach ($kinds as $kind) {
            $condition = $this->condition([$kind], $possible);
            $value = match ($kind) {
                'integer' => '(int) $value',
                'number' => '(float) $value',
                default => '$value',
            };
            $body .= "if ({$condition}) {\n    return {$value};\n}\n\n";
        }

        return $body . $this->failure('Unexpected wire kind', $input);
    }

    /**
     * Keep an unconstrained JSON value without accepting arbitrary PHP objects or resources.
     */
    public function unconstrained(bool $input): string
    {
        $condition = $this->condition(['null', 'boolean', 'number', 'string', 'object']);
        $array = $input ? 'is_array($value)' : '(is_array($value) && array_is_list($value))';
        $body = "if (! ({$condition} || {$array})) {\n    " . $this->failure('Expected JSON-compatible value', $input) . "\n}\n\n";

        return $body . ($input ? 'return is_array($value) && ! array_is_list($value) ? (object) $value : $value;' : 'return $value;');
    }

    /**
     * Match JSON-compatible values without coercing strings or losing integer precision.
     *
     * @param list<string> $kinds
     * @param null|list<string> $possible
     */
    public function condition(array $kinds, ?array $possible = null): string
    {
        $conditions = [];

        foreach ($kinds as $kind) {
            if ($kind === 'integer' || $kind === 'number') {
                $numeric = [];

                if ($possible === null || in_array('integer', $possible, true)) {
                    $numeric[] = 'is_int($value)';
                }

                if ($possible === null || in_array('number', $possible, true)) {
                    $numeric[] = $kind === 'integer'
                        ? '(is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value)'
                        : '(is_float($value) && is_finite($value))';
                }

                $conditions[] = $numeric === [] ? 'false' : '(' . implode(' || ', $numeric) . ')';

                continue;
            }

            $conditions[] = match ($kind) {
                'null' => '$value === null',
                'boolean' => 'is_bool($value)',
                'string' => 'is_string($value)',
                'object' => '$value instanceof ' . $this->import(stdClass::class),
                'array' => '(is_array($value) && array_is_list($value))',
                default => throw new GenerationException("Unknown wire kind [{$kind}]."),
            };
        }

        return $conditions === [] ? 'false' : implode(' || ', $conditions);
    }

    /**
     * Determine which decoded kinds a native parameter admits in part or in full.
     *
     * @return list<string>
     */
    private function parameterKinds(?ReflectionType $type, ExternalMethod $method, bool $complete = false): array
    {
        if ($type === null) {
            return ['null', 'boolean', 'integer', 'number', 'string', 'object', 'array'];
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $kinds = null;

            foreach ($type->getTypes() as $member) {
                $memberKinds = $this->parameterKinds($member, $method, $complete);
                $kinds = $kinds === null ? $memberKinds : ($type instanceof ReflectionUnionType
                    ? array_values(array_unique([...$kinds, ...$memberKinds])) : array_values(array_intersect($kinds, $memberKinds)));
            }

            return $kinds ?? [];
        }

        /** @var ReflectionNamedType $type */
        $kinds = match ($method->typeName($type)) {
            'mixed' => ['null', 'boolean', 'integer', 'number', 'string', 'object', 'array'],
            'null' => ['null'],
            'bool' => ['boolean'],
            'true', 'false' => $complete ? [] : ['boolean'],
            'int' => ['integer'],
            'float' => ['integer', 'number'],
            'string' => ['string'],
            'array', 'iterable' => ['array'],
            'object', stdClass::class => ['object'],
            'callable' => $complete ? [] : ['string', 'array'],
            default => [],
        };

        if ($type->allowsNull() && ! in_array('null', $kinds, true)) {
            $kinds[] = 'null';
        }

        return $kinds;
    }

    /**
     * Generate native parameter checks without interpreting PHPDoc or invoking adapters.
     */
    private function parameterCondition(?ReflectionType $type, ExternalMethod $method): string
    {
        if ($type === null) {
            return 'true';
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $conditions = array_map(fn (ReflectionType $member): string => '(' . $this->parameterCondition($member, $method) . ')', $type->getTypes());

            return implode($type instanceof ReflectionUnionType ? ' || ' : ' && ', $conditions);
        }

        /** @var ReflectionNamedType $type */
        $name = $method->typeName($type);
        $condition = match ($name) {
            'mixed' => 'true',
            'null' => '$value === null',
            'true' => '$value === true',
            'false' => '$value === false',
            'int' => 'is_int($value)',
            'float' => '(is_int($value) || is_float($value))',
            'bool' => 'is_bool($value)',
            'string' => 'is_string($value)',
            'array', 'iterable' => 'is_array($value)',
            'object' => '$value instanceof ' . $this->import(stdClass::class),
            'callable' => 'is_callable($value)',
            default => '$value instanceof ' . $this->import($name),
        };

        return $type->allowsNull() && ! in_array($name, ['mixed', 'null'], true) ? "({$condition} || \$value === null)" : $condition;
    }

    /**
     * Import a class while allowing Nette to resolve short-name collisions.
     */
    private function import(string $class): string
    {
        return Imports::add($this->namespace, $class);
    }

    /**
     * Record a shared narrower and return its imported call target.
     */
    private function wire(string $method): string
    {
        $this->helpers[$method] = true;

        return $this->import($this->sdkNamespace . '\Support\Wire') . '::' . $method;
    }

    /**
     * Throw a wire-located error appropriate to the conversion direction.
     */
    private function failure(string $message, bool $input): string
    {
        return 'throw ' . $this->failureExpression($message, $input) . ';';
    }

    /**
     * Construct a failure usable in both statements and enum fallback expressions.
     */
    private function failureExpression(string $message, bool $input): string
    {
        $class = $this->import($input ? InvalidArgumentException::class : $this->sdkNamespace . '\Exceptions\HydrationException');

        return "new {$class}(" . (new Dumper)->dump($message . ' at [') . " . \$pointer . '].')";
    }
}
