<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Closure;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Support\ClassMetadataCache;
use InvalidArgumentException;
use ReflectionException;
use ReflectionFunction;
use ReflectionParameter;

use function array_key_exists;
use function array_merge;
use function array_values;
use function count;
use function explode;
use function get_class;
use function is_array;
use function is_null;
use function is_object;
use function is_string;
use function method_exists;
use function str_contains;

class BoundMethod
{
    /**
     * Cache of method parameter recipes, keyed by "ClassName::methodName".
     *
     * Stores pre-computed ParameterRecipe arrays for deterministic callables
     * (array callables, Class@method strings, Class::method strings, invocable
     * objects). Closures and global function strings are not cached here.
     *
     * Persists for the worker lifetime. Flushed via flushState()
     * which Container::flush() calls for test isolation.
     *
     * @var array<string, ParameterRecipe[]>
     */
    protected static array $methodRecipes = [];

    /**
     * Cache of function parameter recipes, keyed by fully-qualified function name.
     *
     * Global function strings are deterministic (same name = same parameters),
     * so their ParameterRecipe arrays are cached for the worker lifetime just
     * like method recipes.
     *
     * @var array<string, ParameterRecipe[]>
     */
    protected static array $functionRecipes = [];

    /**
     * Call the given Closure / class@method and inject its dependencies.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws ReflectionException
     * @throws InvalidArgumentException
     */
    public static function call(Container $container, callable|string $callback, array $parameters = [], ?string $defaultMethod = null, ?ReflectionFunction $reflection = null): mixed
    {
        if (static::isCallableWithAtSign($callback) || $defaultMethod) {
            return static::callClass($container, $callback, $parameters, $defaultMethod);
        }

        if (is_string($callback) && method_exists($callback, '__invoke')) {
            return static::callClass($container, $callback, $parameters, '__invoke');
        }

        // Only subclasses need the lazy default passed to callBoundMethod().
        if (static::class !== self::class) {
            return static::callBoundMethod($container, $callback, static fn () => self::invoke($container, $callback, $parameters, $reflection));
        }

        if (is_array($callback) && $container->hasMethodBinding($method = self::normalizeMethod($callback))) {
            return $container->callMethodBinding($method, $callback[0]);
        }

        return self::invoke($container, $callback, $parameters, $reflection);
    }

    /**
     * Invoke the callback with its resolved dependencies.
     *
     * @param array<array-key, mixed> $parameters
     */
    private static function invoke(Container $container, callable|string $callback, array $parameters, ?ReflectionFunction $reflection): mixed
    {
        // A function name is resolved before its dependencies, so a missing one fails as a direct call would.
        return NativeInvoker::call(
            is_string($callback) ? $callback(...) : $callback,
            array_values(static::getMethodDependencies($container, $callback, $parameters, $reflection)),
        );
    }

    /**
     * Call a string reference to a class using Class@method syntax.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws InvalidArgumentException
     */
    protected static function callClass(Container $container, string $target, array $parameters = [], ?string $defaultMethod = null): mixed
    {
        $segments = explode('@', $target);

        // We will assume an @ sign is used to delimit the class name from the method
        // name. We will split on this @ sign and then build a callable array that
        // we can pass right back into the "call" method for dependency binding.
        $method = count($segments) === 2
            ? $segments[1]
            : $defaultMethod;

        if (is_null($method)) {
            throw new InvalidArgumentException('Method not provided.');
        }

        $callback = [$container->make($segments[0]), $method];

        // Unlike Laravel, use the resolved class for contextual bindings, just as for array callables.
        return static::class === self::class
            ? $container->call($callback, $parameters)
            : static::call($container, $callback, $parameters);
    }

    /**
     * Call a method that has been bound to the container.
     */
    protected static function callBoundMethod(Container $container, callable|string $callback, mixed $default): mixed
    {
        if (! is_array($callback)) {
            return Util::unwrapIfClosure($default);
        }

        // Here we need to turn the array callable into a Class@method string we can use to
        // examine the container and see if there are any method bindings for this given
        // method. If there are, we can call this method binding callback immediately.
        $method = static::normalizeMethod($callback);

        if ($container->hasMethodBinding($method)) {
            return $container->callMethodBinding($method, $callback[0]);
        }

        return Util::unwrapIfClosure($default);
    }

    /**
     * Normalize the given callback into a Class@method string.
     *
     * @param array{class-string|object, string} $callback
     */
    protected static function normalizeMethod(array $callback): string
    {
        $class = is_string($callback[0]) ? $callback[0] : get_class($callback[0]);

        return "{$class}@{$callback[1]}";
    }

    /**
     * Get cached parameter recipes for a method, computing on first access.
     *
     * @return ParameterRecipe[]
     */
    protected static function getMethodRecipe(string $className, string $methodName): array
    {
        $key = $className . '::' . $methodName;

        return static::$methodRecipes[$key] ??= static::computeMethodRecipe($className, $methodName);
    }

    /**
     * Compute parameter recipes for a method via reflection.
     *
     * @return ParameterRecipe[]
     */
    protected static function computeMethodRecipe(string $className, string $methodName): array
    {
        $reflector = ClassMetadataCache::reflectMethod($className, $methodName);
        $recipes = [];

        foreach ($reflector->getParameters() as $index => $parameter) {
            $recipes[$index] = ParameterRecipe::fromParameter(
                $parameter,
                $className,
                includeReflectionString: true,
            );
        }

        return $recipes;
    }

    /**
     * Get cached parameter recipes for a global function, computing on first access.
     *
     * @return ParameterRecipe[]
     */
    protected static function getFunctionRecipe(string $functionName): array
    {
        return static::$functionRecipes[$functionName] ??= static::computeFunctionRecipe($functionName);
    }

    /**
     * Compute parameter recipes for a global function via reflection.
     *
     * @return ParameterRecipe[]
     */
    protected static function computeFunctionRecipe(string $functionName): array
    {
        $reflector = new ReflectionFunction($functionName);
        $recipes = [];

        foreach ($reflector->getParameters() as $index => $parameter) {
            $recipes[$index] = ParameterRecipe::fromParameter(
                $parameter,
                $functionName,
                includeReflectionString: true,
            );
        }

        return $recipes;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$methodRecipes = [];
        static::$functionRecipes = [];
    }

    /**
     * Resolve method parameters using cached recipe metadata.
     *
     * @param ParameterRecipe[] $recipes
     * @param array<array-key, mixed> $parameters
     * @return array<array-key, mixed>
     *
     * @throws BindingResolutionException
     */
    protected static function resolveMethodRecipeParameters(Container $container, array $recipes, array &$parameters): array
    {
        $dependencies = [];

        foreach ($recipes as $recipe) {
            $pendingDependencies = [];

            if (array_key_exists($recipe->name, $parameters)) {
                $pendingDependencies[] = $parameters[$recipe->name];
                unset($parameters[$recipe->name]);
            } elseif ($recipe->contextualAttribute !== null) {
                $pendingDependencies[] = $container->resolveFromAttribute(
                    $recipe->contextualAttribute,
                    $recipe->getReflectionParameter(),
                );
            } elseif ($recipe->className !== null) {
                if (array_key_exists($recipe->className, $parameters)) {
                    $pendingDependencies[] = $parameters[$recipe->className];
                    unset($parameters[$recipe->className]);
                } elseif ($recipe->isVariadic) {
                    $variadicDependencies = $container->make($recipe->className);
                    $pendingDependencies = array_merge($pendingDependencies, is_array($variadicDependencies)
                        ? $variadicDependencies
                        : [$variadicDependencies]);
                } elseif ($recipe->hasDefault && ! $container->bound($recipe->className)) {
                    $pendingDependencies[] = $recipe->getDefaultValue();
                } else {
                    $pendingDependencies[] = $container->make($recipe->className);
                }
            } elseif ($recipe->hasDefault) {
                $pendingDependencies[] = $recipe->getDefaultValue();
            } elseif (! $recipe->isOptional && ! array_key_exists($recipe->name, $parameters)) {
                $message = "Unable to resolve dependency [{$recipe->reflectionString}] in class {$recipe->declaringClassName}";
                throw new BindingResolutionException($message);
            }

            if ($recipe->attributes !== []) {
                foreach ($pendingDependencies as $dependency) {
                    $container->fireAfterResolvingAttributeCallbacks($recipe->attributes, $dependency);
                }
            }

            $dependencies = array_merge($dependencies, $pendingDependencies);
        }

        return array_merge($dependencies, array_values($parameters));
    }

    /**
     * Get all dependencies for a given method.
     *
     * Deterministic callables (array callables, Class::method strings, invocable
     * objects, global function strings) use cached ParameterRecipe metadata.
     * Closures use per-call reflection via addDependencyForCallParameter, with
     * an optional pre-built ReflectionFunction to avoid redundant allocation.
     *
     * @param array<array-key, mixed> $parameters
     * @return array<array-key, mixed>
     *
     * @throws ReflectionException
     */
    protected static function getMethodDependencies(Container $container, callable|string $callback, array $parameters = [], ?ReflectionFunction $reflection = null): array
    {
        // Array callables — use cached parameter recipes
        if (is_array($callback)) {
            $className = is_string($callback[0]) ? $callback[0] : $callback[0]::class;
            $recipes = static::getMethodRecipe($className, $callback[1]);

            return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
        }

        // Invocable objects (not closures) — use cached recipes
        if (is_object($callback) && ! $callback instanceof Closure) {
            $recipes = static::getMethodRecipe($callback::class, '__invoke');

            return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
        }

        // String callbacks with :: — use cached recipes
        if (is_string($callback) && str_contains($callback, '::')) {
            [$className, $methodName] = explode('::', $callback);
            $recipes = static::getMethodRecipe($className, $methodName);

            return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
        }

        // Global function strings — use cached recipes
        if (is_string($callback)) {
            $recipes = static::getFunctionRecipe($callback);

            return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
        }

        // Closures — use provided reflection from Container::call() or create
        // new one as fallback. This avoids redundant ReflectionFunction allocation
        // when Container::call() has already reflected the closure.
        $reflection ??= new ReflectionFunction($callback);
        $dependencies = [];

        foreach ($reflection->getParameters() as $parameter) {
            static::addDependencyForCallParameter($container, $parameter, $parameters, $dependencies);
        }

        return array_merge($dependencies, array_values($parameters));
    }

    /**
     * Get the dependency for the given call parameter.
     *
     * @param array<array-key, mixed> $parameters
     * @param array<array-key, mixed> $dependencies
     *
     * @throws BindingResolutionException
     */
    protected static function addDependencyForCallParameter(
        Container $container,
        ReflectionParameter $parameter,
        array &$parameters,
        array &$dependencies,
    ): void {
        $pendingDependencies = [];

        if (array_key_exists($paramName = $parameter->getName(), $parameters)) {
            $pendingDependencies[] = $parameters[$paramName];

            unset($parameters[$paramName]);
        } elseif ($attribute = Util::getContextualAttributeFromDependency($parameter)) {
            $pendingDependencies[] = $container->resolveFromAttribute($attribute, $parameter);
        } elseif (! is_null($className = Util::getParameterClassName($parameter))) {
            if (array_key_exists($className, $parameters)) {
                $pendingDependencies[] = $parameters[$className];

                unset($parameters[$className]);
            } elseif ($parameter->isVariadic()) {
                $variadicDependencies = $container->make($className);

                $pendingDependencies = array_merge($pendingDependencies, is_array($variadicDependencies)
                    ? $variadicDependencies
                    : [$variadicDependencies]);
            } elseif ($parameter->isDefaultValueAvailable() && ! $container->bound($className)) {
                $pendingDependencies[] = $parameter->getDefaultValue();
            } else {
                $pendingDependencies[] = $container->make($className);
            }
        } elseif ($parameter->isDefaultValueAvailable()) {
            $pendingDependencies[] = $parameter->getDefaultValue();
        } elseif (! $parameter->isOptional() && ! array_key_exists($paramName, $parameters)) {
            $declaringClass = $parameter->getDeclaringClass();
            $declaringName = $declaringClass?->getName() ?? $parameter->getDeclaringFunction()->getName();
            $declaringType = $declaringClass === null ? 'function' : 'class';
            $message = "Unable to resolve dependency [{$parameter}] in {$declaringType} {$declaringName}";

            throw new BindingResolutionException($message);
        }

        if ($pendingDependencies !== []) {
            $attributes = $parameter->getAttributes();

            if ($attributes !== []) {
                foreach ($pendingDependencies as $dependency) {
                    $container->fireAfterResolvingAttributeCallbacks($attributes, $dependency);
                }
            }
        }

        $dependencies = array_merge($dependencies, $pendingDependencies);
    }

    /**
     * Determine if the given string is in Class@method syntax.
     */
    protected static function isCallableWithAtSign(mixed $callback): bool
    {
        return is_string($callback) && str_contains($callback, '@');
    }
}
