<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Types\ModelProperty;

use Hypervel\PHPStan\Concerns\HasModelPropertyType;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\Type;

/**
 * PHP stores decimal column names as integers in attribute maps.
 */
class GenericModelPropertyIntegerType extends IntegerType
{
    use HasModelPropertyType;

    /**
     * Check known keys against the model and allow dynamic keys.
     */
    public function accepts(Type $type, bool $strictTypes): AcceptsResult
    {
        if ($type instanceof ConstantIntegerType) {
            if ($this->type->getObjectClassNames() === []) {
                return AcceptsResult::createYes();
            }

            return new AcceptsResult($this->modelPropertyHelper->acceptsPropertyName($this->type, (string) $type->getValue()), []);
        }

        if ($type instanceof self) {
            return $this->type->accepts($type->type, $strictTypes);
        }

        // A range is a compound type that asks this type in return.
        if ($type instanceof CompoundType && ! $type instanceof IntegerRangeType) {
            return $type->isAcceptedBy($this, $strictTypes);
        }

        return $type->isInteger()->yes() ? AcceptsResult::createYes() : AcceptsResult::createNo();
    }

    /**
     * Determine whether the key names a property on this model.
     */
    public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
    {
        if ($type instanceof ConstantIntegerType) {
            return new IsSuperTypeOfResult($this->type->hasInstanceProperty((string) $type->getValue()), []);
        }

        if ($type instanceof self) {
            return $this->type->isSuperTypeOf($type->type);
        }

        if ($type instanceof CompoundType && ! $type instanceof IntegerRangeType) {
            return $type->isSubTypeOf($this);
        }

        return $type->isInteger()->yes() ? IsSuperTypeOfResult::createMaybe() : IsSuperTypeOfResult::createNo();
    }
}
