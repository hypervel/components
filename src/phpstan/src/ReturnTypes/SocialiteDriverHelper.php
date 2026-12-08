<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ReturnTypes;

use Hypervel\PHPStan\Concerns\HasContainer;
use Hypervel\PHPStan\Support\InstanceNames;
use Hypervel\PHPStan\Support\ManagerDriverTypeResolver;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Socialite\Contracts\Factory;
use Hypervel\Socialite\Contracts\Provider;
use Hypervel\Socialite\SocialiteManager;
use PhpParser\Node\Arg;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function array_key_exists;
use function in_array;

/**
 * Types the providers that the booted Socialite manager creates.
 *
 * Mirrors SocialiteManager's driver resolution: a registered custom creator wins,
 * then the manager's own create{Driver}Driver() method. Neither is invoked; their
 * declared return types describe the provider.
 */
#[AutowiredService]
class SocialiteDriverHelper
{
    use HasContainer;

    /**
     * The resolved provider types, keyed by driver name.
     *
     * @var array<string, ?Type>
     */
    private array $driverTypes = [];

    /**
     * The bound Socialite manager and its reflection, or false when the binding is not a Socialite manager.
     *
     * @var null|array{SocialiteManager, ClassReflection}|false
     */
    private false|array|null $manager = null;

    /**
     * Create a new helper instance.
     */
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private ManagerDriverTypeResolver $driverTypeResolver,
        private RuntimeInputs $runtimeInputs,
    ) {
    }

    /**
     * Get the type of the provider a driver() or with() call selects.
     *
     * Returns null when the call's declared return already describes the provider.
     *
     * @param DependencyTracker&Scope $scope
     * @param ?list<string> $receiverClasses the receiving classes, or null for the Socialite facade
     */
    public function getDriverType(string $methodName, ?Arg $name, Scope $scope, Type $declaredType, ?array $receiverClasses = null): ?Type
    {
        $manager = $this->getManager($scope);

        if ($manager === null) {
            return null;
        }

        [, $managerReflection] = $manager;

        if ($receiverClasses !== null) {
            if ($receiverClasses === []) {
                return null;
            }

            foreach ($receiverClasses as $receiverClass) {
                // Another Factory implementation or manager subclass resolves its drivers in its own way.
                if (! in_array($receiverClass, [Factory::class, SocialiteManager::class, $managerReflection->getName()], true)) {
                    return null;
                }
            }
        }

        // with() delegates to driver(), so an override of either replaces the stock selection.
        if ($this->overrides($managerReflection, 'driver') || $this->overrides($managerReflection, $methodName)) {
            return null;
        }

        $names = InstanceNames::fromArgument($name, $scope);

        if ($names === null) {
            return null;
        }

        $types = [];

        foreach ($names as $driverName) {
            $type = $this->getNamedDriverType($manager, $driverName);

            if ($type === null) {
                return null;
            }

            $types[] = $type;
        }

        $providerType = TypeCombinator::union(...$types);

        // A facade or factory declaring a narrower provider keeps its declaration.
        return $declaredType->isSuperTypeOf($providerType)->yes() ? $providerType : null;
    }

    /**
     * Get the type of the provider with the given name, resolving it once per name.
     *
     * @param array{SocialiteManager, ClassReflection} $manager
     */
    private function getNamedDriverType(array $manager, ?string $name): ?Type
    {
        if ($name === null || $name === '') {
            $name = $this->driverTypeResolver->defaultDriverName($manager[0]);

            if ($name === null) {
                return null;
            }
        }

        if (! array_key_exists($name, $this->driverTypes)) {
            $type = $this->driverTypeResolver->resolve($manager[0], $manager[1], $name);
            // An untyped custom creator keeps the declared provider type.
            $this->driverTypes[$name] = $type !== null && (new ObjectType(Provider::class))->isSuperTypeOf($type)->yes()
                ? $type
                : null;
        }

        return $this->driverTypes[$name];
    }

    /**
     * Get the bound Socialite manager and its reflection, declaring the file's dependency on
     * the booted registrations and the manager's declaration.
     *
     * @param DependencyTracker&Scope $scope
     * @return null|array{SocialiteManager, ClassReflection}
     */
    private function getManager(Scope $scope): ?array
    {
        $this->runtimeInputs->track($scope);

        if ($this->manager === null) {
            $manager = $this->resolve(Factory::class);
            $this->manager = $manager instanceof SocialiteManager
                ? [$manager, $this->reflectionProvider->getClass($manager::class)]
                : false;
        }

        if ($this->manager === false) {
            return null;
        }

        $this->runtimeInputs->trackSources($scope, $this->manager[1]->getName(), SocialiteManager::class);

        return $this->manager;
    }

    /**
     * Determine whether the manager overrides the given SocialiteManager method.
     */
    private function overrides(ClassReflection $classReflection, string $methodName): bool
    {
        return $classReflection->getNativeMethod($methodName)->getDeclaringClass()->getName() !== SocialiteManager::class;
    }
}
