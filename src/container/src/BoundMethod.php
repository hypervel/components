<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Closure;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Support\ClassMetadataCache;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionException;
use ReflectionFunction;
use ReflectionParameter;

use function array_key_exists;
use function array_merge;
use function array_values;
use function count;
use function explode;
use function is_array;
use function is_null;
use function is_object;
use function is_string;
use function method_exists;
use function str_contains;
use function strcasecmp;
use function strrpos;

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
            // @phpstan-ignore argument.type (a default method is only given with a class name)
            return static::callClass($container, $callback, $parameters, $defaultMethod);
        }

        if (is_string($callback) && method_exists($callback, '__invoke')) {
            return static::callClass($container, $callback, $parameters, '__invoke');
        }

        // Only subclasses need the lazy default passed to callBoundMethod().
        if (static::class !== self::class) {
            return static::callBoundMethod($container, $callback, static fn (): mixed => self::invoke($container, $callback, $parameters, $reflection));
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
            // @phpstan-ignore callable.nonCallable (a missing function must fail as a direct call would)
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
            // @phpstan-ignore argument.type (the method is called on the resolved instance)
            ? $container->call($callback, $parameters)
            // @phpstan-ignore argument.type (the method is called on the resolved instance)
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
        $class = is_string($callback[0]) ? $callback[0] : $callback[0]::class;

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

        if (isset(static::$methodRecipes[$key])) {
            return static::$methodRecipes[$key];
        }

        // Magic calls take the supplied arguments. Their names can vary with every request.
        if (! method_exists($className, $methodName)) {
            return [];
        }

        return static::$methodRecipes[$key] = static::computeMethodRecipe($className, $methodName);
    }

    /**
     * Compute parameter recipes for a method via reflection.
     *
     * @return ParameterRecipe[]
     */
    protected static function computeMethodRecipe(string $className, string $methodName): array
    {
        // @phpstan-ignore argument.type (method_exists confirmed the class)
        $reflector = ClassMetadataCache::reflectMethod($className, $methodName);

        if (! $reflector->isPublic()) {
            return [];
        }

        $recipes = [];

        foreach ($reflector->getParameters() as $index => $parameter) {
            $recipes[$index] = ParameterRecipe::fromParameter($parameter, $className, forCall: true);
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
            $recipes[$index] = ParameterRecipe::fromParameter($parameter, $reflector->name, forCall: true);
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
            if (array_key_exists($recipe->name, $parameters)) {
                $dependency = $parameters[$recipe->name];
                unset($parameters[$recipe->name]);
            } elseif ($recipe->contextualAttribute !== null) {
                $dependency = $container->resolveFromAttribute(
                    $recipe->contextualAttribute,
                    $recipe->getReflectionParameter(),
                );
            } elseif ($recipe->className !== null) {
                if (array_key_exists($recipe->className, $parameters)) {
                    $dependency = $parameters[$recipe->className];
                    unset($parameters[$recipe->className]);
                } elseif ($recipe->hasDefault && ! $container->hasBindingFor($recipe->className)) {
                    $dependency = $recipe->getDefaultValue();
                } else {
                    $dependency = $container->make($recipe->className);

                    if ($recipe->isVariadic && is_array($dependency)) {
                        self::addVariadicDependencies($container, $dependency, $recipe->attributes, $dependencies);

                        continue;
                    }
                }
            } elseif ($recipe->hasDefault) {
                $dependency = $recipe->getDefaultValue();
            } elseif ($recipe->unresolvableMessage !== null) {
                throw new BindingResolutionException($recipe->unresolvableMessage);
            } else {
                continue;
            }

            if ($recipe->attributes !== []) {
                $container->fireAfterResolvingAttributeCallbacks($recipe->attributes, $dependency);
            }

            $dependencies[] = $dependency;
        }

        return $parameters === [] ? $dependencies : array_merge($dependencies, array_values($parameters));
    }

    /**
     * Get all dependencies for a given method.
     *
     * Methods and named functions use cached parameter recipes. A closure's
     * signature belongs to the instance, even when called as [$closure, '__invoke'].
     *
     * @param array<array-key, mixed> $parameters
     * @return array<array-key, mixed>
     *
     * @throws ReflectionException
     */
    protected static function getMethodDependencies(Container $container, callable|string $callback, array $parameters = [], ?ReflectionFunction $reflection = null): array
    {
        if (is_array($callback)) {
            if (! $callback[0] instanceof Closure || strcasecmp($callback[1], '__invoke') !== 0) {
                $className = is_string($callback[0]) ? $callback[0] : $callback[0]::class;
                $recipes = static::getMethodRecipe($className, $callback[1]);

                return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
            }

            $callback = $callback[0];
        } elseif (is_object($callback) && ! $callback instanceof Closure) {
            $recipes = static::getMethodRecipe($callback::class, '__invoke');

            return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
        } elseif (is_string($callback)) {
            if (str_contains($callback, '::')) {
                [$className, $methodName] = explode('::', $callback);
                $recipes = static::getMethodRecipe($className, $methodName);
            } else {
                $recipes = static::getFunctionRecipe($callback);
            }

            return static::resolveMethodRecipeParameters($container, $recipes, $parameters);
        }

        // @phpstan-ignore argument.type (only closures reach this point)
        $reflection ??= new ReflectionFunction($callback);
        $dependencies = [];

        foreach ($reflection->getParameters() as $parameter) {
            static::addDependencyForCallParameter($container, $parameter, $parameters, $dependencies);
        }

        return $parameters === [] ? $dependencies : array_merge($dependencies, array_values($parameters));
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
        $attributes = $parameter->getAttributes();

        if (array_key_exists($paramName = $parameter->getName(), $parameters)) {
            $dependency = $parameters[$paramName];
            unset($parameters[$paramName]);
        } elseif ($attributes !== [] && $attribute = Util::getContextualAttributeFromDependency($parameter)) {
            $dependency = $container->resolveFromAttribute($attribute, $parameter);
        } elseif (! is_null($className = Util::getParameterClassName($parameter))) {
            if (array_key_exists($className, $parameters)) {
                $dependency = $parameters[$className];
                unset($parameters[$className]);
            } elseif ($parameter->isDefaultValueAvailable() && ! $container->hasBindingFor($className)) {
                $dependency = $parameter->getDefaultValue();
            } else {
                $dependency = $container->make($className);

                if (is_array($dependency) && $parameter->isVariadic()) {
                    self::addVariadicDependencies($container, $dependency, $attributes, $dependencies);

                    return;
                }
            }
        } elseif ($parameter->isDefaultValueAvailable()) {
            $dependency = $parameter->getDefaultValue();
        } elseif ($parameter->isOptional()) {
            return;
        } else {
            $declaringClass = $parameter->getDeclaringClass();
            $declaringName = $declaringClass?->getName() ?? $parameter->getDeclaringFunction()->getName();
            $declaringType = $declaringClass === null ? 'function' : 'class';
            $message = "Unable to resolve dependency [{$parameter}] in {$declaringType} {$declaringName}";

            throw new BindingResolutionException($message);
        }

        if ($attributes !== []) {
            $container->fireAfterResolvingAttributeCallbacks($attributes, $dependency);
        }

        $dependencies[] = $dependency;
    }

    /**
     * Append the services resolved for a variadic class parameter.
     *
     * @param array<array-key, mixed> $services
     * @param list<ReflectionAttribute<object>> $attributes
     * @param array<array-key, mixed> $dependencies
     */
    private static function addVariadicDependencies(Container $container, array $services, array $attributes, array &$dependencies): void
    {
        if ($attributes !== []) {
            foreach ($services as $service) {
                $container->fireAfterResolvingAttributeCallbacks($attributes, $service);
            }
        }

        $dependencies = array_merge($dependencies, $services);
    }

    /**
     * Determine if the given string is in Class@method syntax.
     */
    protected static function isCallableWithAtSign(mixed $callback): bool
    {
        if (! is_string($callback) || ($at = strrpos($callback, '@')) === false) {
            return false;
        }

        // Compare the final delimiters so anonymous Class::method callables stay static while binding::names@method still resolve.
        $separator = strrpos($callback, '::');

        return $separator === false || $at > $separator;
    }
}
