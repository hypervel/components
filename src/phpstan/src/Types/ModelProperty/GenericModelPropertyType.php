<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Types\ModelProperty;

use Hypervel\PHPStan\Concerns\HasModelPropertyType;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;

use function count;
use function explode;
use function sprintf;
use function str_contains;

/**
 * A string naming a database property of a model, written model-property<TModel>.
 */
class GenericModelPropertyType extends StringType
{
    use HasModelPropertyType;

    /**
     * Determine whether the type accepts another, checking a constant string against the model's properties.
     *
     * A "table.column" string is checked against that table on the model's connection.
     */
    public function accepts(Type $type, bool $strictTypes): AcceptsResult
    {
        if ($type instanceof CompoundType) {
            return $type->isAcceptedBy($this, $strictTypes);
        }

        if (count($type->getConstantStrings()) === 1) {
            $givenString = $type->getConstantStrings()[0]->getValue();
            $genericType = $this->getGenericType();

            if ($genericType->getObjectClassNames() === []) {
                return AcceptsResult::createYes();
            }

            if (str_contains($givenString, ' as ')) {
                $givenString = explode(' as ', $givenString)[0];
            }

            if (str_contains($givenString, '.')) {
                $parts = explode('.', $givenString);

                if (count($parts) !== 2) {
                    return AcceptsResult::createYes();
                }

                [$tableName, $propertyName] = $parts;

                // Unlike upstream, "table.*" selects every column, as "*" does.
                if ($propertyName === '*') {
                    return AcceptsResult::createYes();
                }

                foreach ($genericType->getObjectClassReflections() as $classReflection) {
                    if ($this->modelPropertyHelper->hasTableColumn($classReflection, $tableName, $propertyName)) {
                        return AcceptsResult::createYes();
                    }
                }

                return AcceptsResult::createNo([sprintf('Database table "%s" does not have column "%s"', $tableName, $propertyName)]);
            }

            $accepted = $this->modelPropertyHelper->acceptsPropertyName($genericType, $givenString);
            $reasons = [];

            if (! $accepted->yes()) {
                $reasons[] = sprintf('The given string should be a property of %s, %s given.', $this->type->describe(VerbosityLevel::value()), $givenString);
            }

            return new AcceptsResult($accepted, $reasons);
        }

        if ($type instanceof self) {
            return new AcceptsResult($this->getGenericType()->accepts($type->getGenericType(), $strictTypes)->result, [sprintf('The given string should be a property of %s', $this->type->describe(VerbosityLevel::value()))]);
        }

        if ($type->isString()->yes()) {
            // It is an arbitrary string, so we cannot check if it is a property of the model.
            // We return yes to not cause issues on levels 7+
            return AcceptsResult::createYes();
        }

        return AcceptsResult::createNo();
    }

    /**
     * Determine whether the type is a supertype of another.
     */
    public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
    {
        $constantStrings = $type->getConstantStrings();

        if (count($constantStrings) === 1) {
            // Unlike upstream, an unknown property stays maybe. Unlike accepts(), an abstract model is
            // not yes either: union simplification would drop alternatives such as '*' from stub types.
            return new IsSuperTypeOfResult($this->getGenericType()->hasInstanceProperty($constantStrings[0]->getValue()), []);
        }

        if ($type instanceof self) {
            return $this->getGenericType()->isSuperTypeOf($type->getGenericType());
        }

        if ($type instanceof CompoundType) {
            return $type->isSubTypeOf($this);
        }

        // Unlike upstream, an arbitrary string may name a property, as accepts() allows. PHPStan rechecks an
        // accepted intersection, such as a non-empty array with string keys, through isSuperTypeOf().
        return $type->isString()->yes() ? IsSuperTypeOfResult::createMaybe() : IsSuperTypeOfResult::createNo();
    }

    /**
     * Infer the model template type from a received type.
     */
    public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
    {
        // @phpstan-ignore phpstanApi.instanceofType (Each member infers on its own, as in PHPStan's generic types.)
        if ($receivedType instanceof UnionType || $receivedType instanceof IntersectionType) {
            return $receivedType->inferTemplateTypesOn($this);
        }

        $constantStrings = $receivedType->getConstantStrings();

        if (count($constantStrings) === 1) {
            $typeToInfer = new ObjectType($constantStrings[0]->getValue());
        } elseif ($receivedType instanceof self) {
            $typeToInfer = $receivedType->type;
        } elseif ($receivedType->isClassString()->yes()) {
            $typeToInfer = $this->getGenericType();

            if ($typeToInfer instanceof TemplateType) {
                $typeToInfer = $typeToInfer->getBound();
            }

            $typeToInfer = TypeCombinator::intersect($typeToInfer, new ObjectWithoutClassType);
        } else {
            return TemplateTypeMap::createEmpty();
        }

        if (! $this->getGenericType()->isSuperTypeOf($typeToInfer)->no()) {
            return $this->getGenericType()->inferTemplateTypes($typeToInfer);
        }

        return TemplateTypeMap::createEmpty();
    }
}
