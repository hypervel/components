<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ClosureTypes;

use Hypervel\ActivityLog\ActivityLogManager;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\ClickHouse\ClickHouseManager;
use Hypervel\ClickHouse\Connection as ClickHouseConnection;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Database\Schema\SchemaProxy;
use Hypervel\PHPStan\Reflection\MacroRegistrationMethodReflection;
use Hypervel\PHPStan\Support\FacadeHelper;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Traits\Macroable;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\MethodParameterClosureThisExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticMethodParameterClosureThisExtension;
use PHPStan\Type\Type;

use function count;

/**
 * Bind non-static macro closures to their host. A param-closure-this tag would
 * also require static closures to be bindable, though Macroable accepts them.
 *
 * @internal
 */
#[AutowiredService]
class MacroClosureThisExtension implements MethodParameterClosureThisExtension, StaticMethodParameterClosureThisExtension
{
    /**
     * Create the extension.
     */
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private FacadeHelper $facades,
    ) {
    }

    /**
     * Determine whether the argument can register a macro.
     */
    public function isMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $methodReflection->getName() === 'macro' && $parameter->getName() === 'macro';
    }

    /**
     * Bind the macro to the object that runs it.
     */
    public function getClosureThisTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        ParameterReflection $parameter,
        Scope $scope,
    ): ?Type {
        return $this->macroHost($methodReflection->getDeclaringClass(), $scope->getType($methodCall->var));
    }

    /**
     * Determine whether the call can register a macro on a class or facade.
     */
    public function isStaticMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $this->isMethodSupported($methodReflection, $parameter);
    }

    /**
     * Bind a global macro to the class that runs it.
     */
    public function getClosureThisTypeFromStaticMethodCall(
        MethodReflection $methodReflection,
        StaticCall $methodCall,
        ParameterReflection $parameter,
        Scope $scope,
    ): ?Type {
        $class = $methodReflection->getDeclaringClass();

        if ($methodReflection->getPrototype() instanceof MacroRegistrationMethodReflection) {
            return new ObjectType($class->getName());
        }

        $calledOn = $methodCall->class instanceof Name
            ? $scope->resolveTypeByName($methodCall->class)
            : $scope->getType($methodCall->class)->getObjectTypeOrClassStringObjectType();

        if ($class->is(Facade::class) && ! $class->hasNativeMethod('macro')) {
            // A child facade can select a different root, which may itself inherit macro().
            $facades = $calledOn->getObjectClassReflections();

            if (count($facades) !== 1 || ! FacadeHelper::forwardsToRoot($facades[0])) {
                return null;
            }

            $root = $this->facades->getRootClass($facades[0], $scope);

            if ($root === null) {
                return null;
            }

            $calledOn = new ObjectType($root);
            $class = $this->reflectionProvider->getClass($root);

            if (! $class->hasMethod('macro')) {
                return null;
            }

            $class = $class->getMethod('macro', $scope)->getDeclaringClass();
        }

        return $this->macroHost($class, $calledOn);
    }

    /**
     * Resolve forwarded registrations without losing the concrete type of inherited macros.
     */
    private function macroHost(ClassReflection $class, Type $receiver): ?Type
    {
        $target = match (true) {
            $class->getName() === RedisProxy::class => RedisConnection::class,
            $class->getName() === ActivityLogManager::class => ActivityLogger::class,
            $class->getName() === SchemaProxy::class => SchemaBuilder::class,
            // The ClickHouse connection inherits macro() from the base database connection.
            $receiver->getObjectClassNames() === [ClickHouseManager::class] => ClickHouseConnection::class,
            default => null,
        };

        if ($target !== null) {
            return $this->reflectionProvider->hasClass($target) ? new ObjectType($target) : null;
        }

        if (! $this->usesMacroable($class)) {
            return null;
        }

        // A manager or facade can expose the host's method through a mixin.
        $host = new ObjectType($class->getName());

        return $host->isSuperTypeOf($receiver)->yes() ? $receiver : $host;
    }

    /**
     * Check that macro() comes from the trait and has not been overridden.
     */
    private function usesMacroable(ClassReflection $class): bool
    {
        return $class->hasNativeMethod('macro')
            && $class->getNativeReflection()->getMethod('macro')->getFileName()
                === $this->reflectionProvider->getClass(Macroable::class)->getFileName();
    }
}
