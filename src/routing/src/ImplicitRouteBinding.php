<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BackedEnum;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Hypervel\Support\Reflector;
use Hypervel\Support\StrCache;
use ReflectionNamedType;
use WeakMap;

use function array_key_exists;
use function assert;
use function is_a;
use function is_string;

/**
 * @phpstan-type BindingParameters array{array<string, class-string<UrlRoutable>>, array<string, class-string<BackedEnum>>}
 */
class ImplicitRouteBinding
{
    /**
     * Model and enum bindings keyed by action.
     *
     * @var array<string, BindingParameters>
     */
    protected static array $signatureCache = [];

    /**
     * Model and enum bindings keyed by callable object.
     *
     * WeakMap ensures signature metadata disappears with the callable, preventing
     * stale binding metadata from leaking to later objects that reuse an object ID.
     *
     * @var null|WeakMap<object, BindingParameters>
     */
    protected static ?WeakMap $objectSignatureCache = null;

    /**
     * Flush the static signature cache.
     *
     * Clears the process-wide signature caches shared by every coroutine;
     * next resolution re-reflects.
     */
    public static function flushCache(): void
    {
        static::$signatureCache = [];
        static::$objectSignatureCache = new WeakMap;
    }

    /**
     * Resolve the implicit route bindings for the given route.
     *
     * @throws ModelNotFoundException<UrlRoutable>
     * @throws BackedEnumCaseNotFoundException
     */
    public static function resolveForRoute(Container $container, Route $route): void
    {
        $parameters = $route->parameters();

        if ($parameters === []) {
            return;
        }

        $action = $route->getAction('uses');

        if (is_string($action)) {
            [$bindings, $backedEnumParameters] = static::$signatureCache[$action] ??= self::bindingParameters($route);
        } else {
            $cache = static::$objectSignatureCache ??= new WeakMap;
            [$bindings, $backedEnumParameters] = $cache[$action] ??= self::bindingParameters($route);
        }

        static::resolveBackedEnumsForRoute($route, $parameters, $backedEnumParameters);

        foreach ($bindings as $name => $class) {
            if (! $parameterName = static::getParameterName($name, $parameters)) {
                continue;
            }

            $parameterValue = $parameters[$parameterName];

            if ($parameterValue instanceof UrlRoutable) {
                continue;
            }

            $instance = $container->make($class);

            $parent = $route->parentOfParameter($parameterName);

            // Soft-delete resolution exists only on models; other UrlRoutable implementations use the contract methods.
            $withTrashed = $route->allowsTrashedBindings() && $instance instanceof Model && $instance::isSoftDeletable();

            // Only a missing result becomes a 404. Database errors may come from scopes or custom bindings.
            if ($parent instanceof UrlRoutable
                && ! $route->preventsScopedBindings()
                && ($route->enforcesScopedBindings() || array_key_exists($parameterName, $route->bindingFields()))) {
                $childRouteBindingMethod = $withTrashed && $parent instanceof Model
                    ? 'resolveSoftDeletableChildRouteBinding'
                    : 'resolveChildRouteBinding';

                $model = $parent->{$childRouteBindingMethod}(
                    $parameterName,
                    $parameterValue,
                    $route->bindingFieldFor($parameterName)
                );
            } else {
                $routeBindingMethod = $withTrashed ? 'resolveSoftDeletableRouteBinding' : 'resolveRouteBinding';
                $model = $instance->{$routeBindingMethod}($parameterValue, $route->bindingFieldFor($parameterName));
            }

            if (! $model) {
                throw (new ModelNotFoundException)->setModel($instance::class, $parameterValue === null ? [] : [$parameterValue]);
            }

            $route->setParameter($parameterName, $model);
        }
    }

    /**
     * Get the model and enum classes by action parameter name.
     *
     * @return BindingParameters
     */
    private static function bindingParameters(Route $route): array
    {
        $bindings = [];
        foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $parameter) {
            $class = Reflector::getParameterClassName($parameter);
            assert($class !== null && is_a($class, UrlRoutable::class, true));
            $bindings[$parameter->getName()] = $class;
        }

        $enums = [];
        foreach ($route->signatureParameters(['backedEnum' => true]) as $parameter) {
            $type = $parameter->getType();
            assert($type instanceof ReflectionNamedType);
            $class = $type->getName();
            assert(is_a($class, BackedEnum::class, true));
            $enums[$parameter->getName()] = $class;
        }

        return [$bindings, $enums];
    }

    /**
     * Resolve the backed enum route bindings for the route.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, class-string<BackedEnum>> $backedEnumParameters
     *
     * @throws BackedEnumCaseNotFoundException
     */
    protected static function resolveBackedEnumsForRoute(Route $route, array $parameters, array $backedEnumParameters): void
    {
        foreach ($backedEnumParameters as $name => $backedEnumClass) {
            if (! $parameterName = static::getParameterName($name, $parameters)) {
                continue;
            }

            $parameterValue = $parameters[$parameterName];

            if ($parameterValue === null) {
                continue;
            }

            if (! $parameterValue instanceof $backedEnumClass) {
                $value = (string) $parameterValue;
                $parameterValue = $backedEnumClass::tryFrom($value)
                    ?? throw new BackedEnumCaseNotFoundException($backedEnumClass, $value);
            }

            $route->setParameter($parameterName, $parameterValue);
        }
    }

    /**
     * Return the parameter name if it exists in the given parameters.
     *
     * @param array<string, mixed> $parameters
     */
    protected static function getParameterName(string $name, array $parameters): ?string
    {
        if (array_key_exists($name, $parameters)) {
            return $name;
        }

        if (array_key_exists($snakedName = StrCache::snake($name), $parameters)) {
            return $snakedName;
        }

        return null;
    }
}
