<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\ClosureTypes;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Filesystem\Concerns\InteractsWithPooledFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\PHPStan\ReturnTypes\ModelFactoryDynamicStaticMethodReturnTypeExtension;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Facades\Storage;
use Hypervel\Support\RebindsCallbacksToSelf;
use Hypervel\Support\Str;
use Hypervel\View\Compilers\BladeCompiler;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Type\MethodParameterClosureThisExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticMethodParameterClosureThisExtension;
use PHPStan\Type\Type;

use function count;
use function str_starts_with;

/**
 * Infer $this for callbacks that also accept static closures. PHPStan rejects
 * static closures on parameters with a param-closure-this tag.
 *
 * @internal
 */
#[AutowiredService]
class BoundClosureThisExtension implements MethodParameterClosureThisExtension, StaticMethodParameterClosureThisExtension
{
    /**
     * Create the callback binding extension.
     */
    public function __construct(private ModelFactoryDynamicStaticMethodReturnTypeExtension $factories)
    {
    }

    /**
     * Determine whether the method can rebind this callback.
     */
    public function isMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        $method = $methodReflection->getName();
        $name = $parameter->getName();

        return match ($method) {
            'command', 'extend', 'buildTemporaryUrlsUsing', 'buildTemporaryUploadUrlsUsing' => $name === 'callback',
            'directive', 'bindDirective' => $name === 'handler',
            'factory' => ($name === 'count' || $name === 'state') && isset($methodReflection->getDeclaringClass()->getTraits(true)[HasFactory::class]),
            'state', 'prependState' => $name === 'state' && $methodReflection->getDeclaringClass()->is(Factory::class),
            'new', 'raw', 'make', 'makeOne', 'create', 'createQuietly', 'createOne', 'createOneQuietly' => $name === 'attributes' && $methodReflection->getDeclaringClass()->is(Factory::class),
            default => (str_starts_with($method, 'has') || str_starts_with($method, 'for'))
                && $methodReflection->getDeclaringClass()->is(Factory::class)
                && ! $methodReflection->getDeclaringClass()->hasNativeMethod($method),
        };
    }

    /**
     * Determine whether a static or facade call can rebind this callback.
     */
    public function isStaticMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $this->isMethodSupported($methodReflection, $parameter);
    }

    /**
     * Get the object that runs the callback for an instance call.
     */
    public function getClosureThisTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, ParameterReflection $parameter, Scope $scope): ?Type
    {
        return $this->callbackHost($methodReflection, $methodCall, $scope);
    }

    /**
     * Get the object that runs the callback for a static or facade call.
     */
    public function getClosureThisTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, ParameterReflection $parameter, Scope $scope): ?Type
    {
        return $this->callbackHost($methodReflection, $methodCall, $scope);
    }

    /**
     * Resolve the callback's receiver at registration.
     */
    private function callbackHost(MethodReflection $method, MethodCall|StaticCall $call, Scope $scope): ?Type
    {
        $class = $method->getDeclaringClass();
        $name = $method->getName();

        switch ($name) {
            case 'command':
            case 'extend':
                $host = $method->getVariants()[0]->getReturnType();
                $classes = $host->getObjectClassReflections();

                return count($classes) === 1 && isset($classes[0]->getTraits(true)[RebindsCallbacksToSelf::class]) ? $host : null;
            case 'directive':
            case 'bindDirective':
                if (! $class->is(BladeCompiler::class) && ! $class->is(Blade::class)) {
                    return null;
                }

                if ($name === 'directive') {
                    $bind = ArgumentsNormalizer::getArgByPositionOrName($call->getArgs(), 2, 'bind');

                    if ($bind === null || ! $scope->getType($bind->value)->isTrue()->yes()) {
                        return null;
                    }
                }

                return new ObjectType(BladeCompiler::class);
            case 'buildTemporaryUrlsUsing':
            case 'buildTemporaryUploadUrlsUsing':
                $adapter = new ObjectType(FilesystemAdapter::class);

                if ($call instanceof MethodCall && $class->getName() === FilesystemAdapter::class) {
                    $receiver = $scope->getType($call->var);

                    return $adapter->isSuperTypeOf($receiver)->yes() ? $receiver : $adapter;
                }

                // Pooled and decorated disks bind to the underlying adapter.
                return $class->is(FilesystemAdapter::class) || $class->is(FilesystemManager::class)
                    || $class->is(Storage::class) || isset($class->getTraits(true)[InteractsWithPooledFilesystem::class])
                    ? $adapter
                    : null;
            case 'factory':
                return $this->factories->getFactoryType($call instanceof StaticCall ? $call : $scope->getType($call->var), $scope);
            case 'new':
                return $method->getVariants()[0]->getReturnType();
        }

        if (! $call instanceof MethodCall) {
            return null;
        }

        $factory = $scope->getType($call->var);

        if ($class->hasNativeMethod($name)) {
            return $factory;
        }

        // A magic has* or for* call registers the state on the related factory.
        $model = $factory->getTemplateType(Factory::class, 'TModel');
        $relationship = Str::camel(Str::substr($name, 3));

        if (! $model->hasMethod($relationship)->yes()) {
            return null;
        }

        $relation = $model->getMethod($relationship, $scope)->getVariants()[0]->getReturnType();
        $related = $relation->getTemplateType(Relation::class, 'TRelatedModel');

        $host = $this->factories->getFactoryType($related, $scope);

        return $host !== null && (new ObjectType(Factory::class))->isSuperTypeOf($host)->yes() ? $host : null;
    }
}
