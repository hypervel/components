<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Hypervel\Contracts\Container\ContextualAttribute;
use LogicException;
use ReflectionAttribute;
use ReflectionParameter;
use UnitEnum;

use function is_array;
use function is_object;

/**
 * Cached dependency parameter metadata.
 *
 * Stores the result of analyzing one constructor, method, or function
 * parameter. Recipes are reused for the worker lifetime, avoiding repeated
 * reflection on every container build or method call.
 *
 * @internal
 */
class ParameterRecipe
{
    /**
     * @param null|bool $refreshDefault null until the first use determines whether the default needs a fresh value
     * @param list<ReflectionAttribute<object>> $attributes
     * @param null|ReflectionAttribute<ContextualAttribute> $contextualAttribute
     */
    public function __construct(
        public readonly string $name,
        public readonly string $declaringClassName,
        public readonly ?string $className,
        public readonly bool $hasType,
        public readonly bool $hasDefault,
        public private(set) mixed $default,
        public private(set) ?bool $refreshDefault,
        public readonly bool $isVariadic,
        public readonly bool $isOptional,
        public readonly bool $allowsNull,
        public readonly array $attributes,
        public readonly ?ReflectionAttribute $contextualAttribute,
        public private(set) ?ReflectionParameter $reflectionParameter,
        public readonly string $reflectionString = '',
    ) {
    }

    /**
     * Create a cached recipe from a reflected parameter.
     */
    public static function fromParameter(
        ReflectionParameter $parameter,
        string $declaringClassName,
        bool $includeReflectionString = false,
    ): self {
        $hasDefault = $parameter->isDefaultValueAvailable();
        $contextualAttribute = Util::getContextualAttributeFromDependency($parameter);

        return new self(
            name: $parameter->getName(),
            declaringClassName: $parameter->getDeclaringClass()?->getName() ?? $declaringClassName,
            className: Util::getParameterClassName($parameter),
            hasType: $parameter->hasType(),
            hasDefault: $hasDefault,
            default: null,
            refreshDefault: $hasDefault ? null : false,
            isVariadic: $parameter->isVariadic(),
            isOptional: $parameter->isOptional(),
            allowsNull: $parameter->allowsNull(),
            attributes: $parameter->getAttributes(),
            contextualAttribute: $contextualAttribute,
            reflectionParameter: $hasDefault || $contextualAttribute !== null ? $parameter : null,
            reflectionString: $includeReflectionString ? (string) $parameter : '',
        );
    }

    /**
     * Get the parameter's default value.
     */
    public function getDefaultValue(): mixed
    {
        if ($this->refreshDefault === false) {
            return $this->default;
        }

        // Reading a default can run a constructor, even inside an array.
        $value = $this->getReflectionParameter()->getDefaultValue();

        if ($this->refreshDefault === null) {
            if (self::containsRefreshableObject($value)) {
                $this->refreshDefault = true;
            } else {
                $this->default = $value;
                $this->refreshDefault = false;

                if ($this->contextualAttribute === null) {
                    $this->reflectionParameter = null;
                }
            }
        }

        return $value;
    }

    /**
     * Get the reflected parameter retained for dynamic resolution.
     */
    public function getReflectionParameter(): ReflectionParameter
    {
        return $this->reflectionParameter
            ?? throw new LogicException('No reflected parameter is retained for this recipe.');
    }

    /**
     * Determine whether a default contains a non-enum object.
     */
    protected static function containsRefreshableObject(mixed $value): bool
    {
        if ($value instanceof UnitEnum) {
            return false;
        }

        if (is_object($value)) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (self::containsRefreshableObject($item)) {
                return true;
            }
        }

        return false;
    }
}
