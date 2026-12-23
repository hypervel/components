<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Methods;

use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\PendingEventAttributes;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\PHPStan\Reflection\DynamicMethodReflection;
use Hypervel\PHPStan\Reflection\ProxiedMethodReflection;
use Hypervel\PHPStan\Reflection\StaticMethodReflection;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Support\Facades\Schedule as ScheduleFacade;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\FunctionVariant;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\MethodsClassReflectionExtension;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;

use function array_map;
use function in_array;

#[AutowiredService]
class ScheduleMethodsExtension implements MethodsClassReflectionExtension
{
    /**
     * Create a schedule methods extension.
     */
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private MacroMethodsClassReflectionExtension $macros,
        private RuntimeInputs $runtimeInputs,
    ) {
    }

    /**
     * Determine whether the scheduler records the call for each event in a group.
     */
    public function hasMethod(ClassReflection $classReflection, string $methodName): bool
    {
        if ($classReflection->is(PendingEventAttributes::class)) {
            $this->runtimeInputs->track($classReflection);
        } elseif ($classReflection->is(Schedule::class) || $classReflection->is(ScheduleFacade::class)) {
            // Before a group starts, the scheduler and its pending attributes handle their own methods first.
            if ($this->macros->hasMacro($classReflection, $methodName)
                || $this->hasPublicMethod($classReflection, PendingEventAttributes::class, $methodName)
                || ($classReflection->is(ScheduleFacade::class) && $this->hasPublicMethod($classReflection, Schedule::class, $methodName))
            ) {
                return false;
            }
        } else {
            return false;
        }

        $this->runtimeInputs->trackClass($classReflection, Event::class);

        return in_array($methodName, PendingEventAttributes::DEFERRED_EVENT_METHODS, true)
            || $this->macros->hasMacro($this->reflectionProvider->getClass(Event::class), $methodName);
    }

    /**
     * Determine whether the target handles the call before __call runs.
     *
     * @param class-string $target
     */
    private function hasPublicMethod(ClassReflection $receiver, string $target, string $methodName): bool
    {
        $this->runtimeInputs->trackClass($receiver, $target);
        $class = $this->reflectionProvider->getClass($target);

        return $class->hasNativeMethod($methodName) && $class->getNativeMethod($methodName)->isPublic();
    }

    /**
     * Keep the event's parameters but return the group, since the event runs the call later.
     */
    public function getMethod(ClassReflection $classReflection, string $methodName): MethodReflection
    {
        $target = $this->reflectionProvider->getClass(Event::class)->getMethod($methodName, new OutOfClassScope);
        $group = new ObjectType(PendingEventAttributes::class);
        $method = new DynamicMethodReflection($classReflection, $methodName, array_map(
            static fn (ParametersAcceptor $variant): FunctionVariant => ProxiedMethodReflection::proxyVariant($variant, $group),
            $target->getVariants(),
        ));

        return $classReflection->is(ScheduleFacade::class) ? new StaticMethodReflection($method) : $method;
    }
}
