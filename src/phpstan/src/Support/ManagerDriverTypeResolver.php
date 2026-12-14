<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Support;

use BackedEnum;
use Closure;
use Hypervel\Support\Manager;
use InvalidArgumentException;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ClosureTypeFactory;
use PHPStan\Type\ConstantTypeHelper;
use PHPStan\Type\Type;
use UnitEnum;

/**
 * Resolves the declared type of a named driver created by a booted Manager subclass.
 *
 * Uses declared return types from custom creators and create*Driver() methods so
 * analysis never constructs drivers that may need secrets, extensions or connections.
 *
 * @internal
 */
#[AutowiredService]
class ManagerDriverTypeResolver
{
    /**
     * Create a new manager driver type resolver.
     */
    public function __construct(
        private ClosureTypeFactory $closureTypeFactory,
    ) {
    }

    /**
     * Get the default driver name the booted manager selects, or null when it has none.
     */
    public function defaultDriverName(Manager $manager): ?string
    {
        try {
            $driver = $manager->getDefaultDriver();
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($driver === null) {
            return null;
        }

        return $driver instanceof UnitEnum
            ? ($driver instanceof BackedEnum ? (string) $driver->value : $driver->name)
            : $driver;
    }

    /**
     * Resolve the declared type of the driver the booted manager creates for the given name.
     */
    public function resolve(Manager $manager, ClassReflection $managerReflection, string $driver): ?Type
    {
        /** @var null|Closure $creator */
        $creator = (fn (): ?Closure => $this->customCreators[$driver] ?? null)->call($manager);

        if ($this->overrides($managerReflection, 'createDriver')) {
            $type = $this->getReturnType($managerReflection, 'createDriver');
        } elseif ($creator !== null) {
            $type = $this->overrides($managerReflection, 'callCustomCreator')
                ? $this->getReturnType($managerReflection, 'callCustomCreator')
                : $this->closureTypeFactory->fromClosureObject($creator)->getReturnType();
        } elseif ($this->overrides($managerReflection, 'getCreatorMethod')) {
            return null;
        } else {
            $method = (fn (): ?string => $this->getCreatorMethod($driver))->call($manager);

            if ($method === null) {
                return null;
            }

            $type = $this->getReturnType($managerReflection, $method);
        }

        // Manager::driver() keeps returning a driver it already created, even after extend() registers another creator.
        // Its class is exact, so a parent of the computed type does not fit either.
        $cached = $manager->getDrivers()[$driver] ?? null;

        if ($cached !== null && ! $type->isSuperTypeOf(ConstantTypeHelper::getTypeFromValue($cached))->yes()) {
            return null;
        }

        return $type;
    }

    /**
     * Determine whether the manager overrides the given Manager method.
     */
    private function overrides(ClassReflection $classReflection, string $methodName): bool
    {
        return $classReflection->getNativeMethod($methodName)->getDeclaringClass()->getName() !== Manager::class;
    }

    /**
     * Get the declared return type of the manager's method.
     */
    private function getReturnType(ClassReflection $classReflection, string $methodName): Type
    {
        return $classReflection->getNativeMethod($methodName)->getOnlyVariant()->getReturnType();
    }
}
