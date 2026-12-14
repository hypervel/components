<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Container;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;
use LogicException;
use Psr\Container\ContainerInterface;

interface Container extends ContainerInterface
{
    /**
     * @template TClass of object
     *
     * @param class-string<TClass>|string $id
     * @return ($id is class-string<TClass> ? TClass : mixed)
     */
    public function get(string $id): mixed;

    /**
     * Determine if the given abstract type has been bound.
     */
    public function bound(string $abstract): bool;

    /**
     * Alias a type to a different name.
     *
     * @throws LogicException
     */
    #[BootOnly(whenShared: true)]
    public function alias(string $abstract, string $alias): void;

    /**
     * Get the alias for an abstract if available.
     */
    public function getAlias(string $abstract): string;

    /**
     * Assign a set of tags to a given binding.
     *
     * @param array<array-key, string>|string $abstracts
     * @param array<array-key, string>|string $tags
     */
    #[BootOnly(whenShared: true)]
    public function tag(array|string $abstracts, array|string $tags, string ...$moreTags): void;

    /**
     * Resolve all of the bindings for a given tag.
     *
     * @return iterable<int, mixed>
     */
    public function tagged(string $tag): iterable;

    /**
     * Register a binding with the container.
     */
    #[BootOnly(whenShared: true)]
    public function bind(Closure|string $abstract, Closure|string|null $concrete = null, bool $shared = false): void;

    /**
     * Bind a callback to resolve with Container::call.
     *
     * @param array{string, string}|string $method
     */
    #[BootOnly(whenShared: true)]
    public function bindMethod(array|string $method, Closure $callback): void;

    /**
     * Register a binding if it hasn't already been registered.
     */
    #[BootOnly(whenShared: true)]
    public function bindIf(Closure|string $abstract, Closure|string|null $concrete = null, bool $shared = false): void;

    /**
     * Register a shared binding in the container.
     */
    #[BootOnly(whenShared: true)]
    public function singleton(Closure|string $abstract, Closure|string|null $concrete = null): void;

    /**
     * Register a shared binding if it hasn't already been registered.
     */
    #[BootOnly(whenShared: true)]
    public function singletonIf(Closure|string $abstract, Closure|string|null $concrete = null): void;

    /**
     * Register a scoped binding in the container.
     */
    #[BootOnly(whenShared: true)]
    public function scoped(Closure|string $abstract, Closure|string|null $concrete = null): void;

    /**
     * Register a scoped binding if it hasn't already been registered.
     */
    #[BootOnly(whenShared: true)]
    public function scopedIf(Closure|string $abstract, Closure|string|null $concrete = null): void;

    /**
     * Determine if a given abstract is a scoped binding.
     */
    public function isScoped(string $abstract): bool;

    /**
     * Determine if the object is a resolved scoped instance in this coroutine.
     */
    public function isScopedInstance(mixed $instance): bool;

    /**
     * Determine if a scoped binding has already been resolved in this coroutine.
     */
    public function resolvedScoped(string $abstract): bool;

    /**
     * Determine if the container holds a worker-shared instance for the given type.
     */
    public function resolvedShared(string $abstract): bool;

    /**
     * "Extend" an abstract type in the container.
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $abstract, Closure $closure): void;

    /**
     * Register an existing instance as shared in the container.
     *
     * @template TInstance of mixed
     *
     * @param TInstance $instance
     * @return TInstance
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function instance(string $abstract, mixed $instance): mixed;

    /**
     * Remove a resolved instance from the instance cache.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetInstance(string $abstract): void;

    /**
     * Add a contextual binding to the container.
     */
    #[BootOnly(whenShared: true)]
    public function addContextualBinding(string $concrete, string $abstract, mixed $implementation): void;

    /**
     * Define a contextual binding.
     *
     * @param array<array-key, string>|string $concrete
     */
    #[BootOnly(whenShared: true)]
    public function when(string|array $concrete): ContextualBindingBuilder;

    /**
     * Define a contextual binding based on an attribute.
     */
    #[BootOnly(whenShared: true)]
    public function whenHasAttribute(string $attribute, Closure $handler): void;

    /**
     * Get a closure to resolve the given type from the container.
     *
     * @template TClass of object
     *
     * @param class-string<TClass>|string $abstract
     * @return ($abstract is class-string<TClass> ? Closure(): TClass : Closure(): mixed)
     */
    public function factory(string $abstract): Closure;

    /**
     * Flush the container of all bindings and resolved instances.
     */
    #[TestsOnly]
    public function flush(): void;

    /**
     * Resolve the given type from the container.
     *
     * @template TClass of object
     *
     * @param class-string<TClass>|string $abstract
     * @param array<array-key, mixed> $parameters
     * @return ($abstract is class-string<TClass> ? TClass : mixed)
     *
     * @throws BindingResolutionException
     */
    public function make(string $abstract, array $parameters = []): mixed;

    /**
     * An alias function name for make().
     *
     * @template TClass of object
     *
     * @param class-string<TClass>|string $abstract
     * @param array<array-key, mixed> $parameters
     * @return ($abstract is class-string<TClass> ? TClass : mixed)
     *
     * @throws BindingResolutionException
     */
    public function makeWith(string $abstract, array $parameters = []): mixed;

    /**
     * Resolve the given type with a transient implicit lifetime.
     *
     * Explicit lifetimes remain authoritative.
     *
     * @template TClass of object
     *
     * @param class-string<TClass>|string $abstract
     * @return ($abstract is class-string<TClass> ? TClass : mixed)
     *
     * @throws BindingResolutionException
     */
    public function makeTransient(string $abstract): mixed;

    /**
     * Instantiate a concrete instance of the given type.
     *
     * Unlike make(), this always creates a fresh instance — it bypasses
     * bindings, aliases, and singleton/auto-singleton caching.
     *
     * @template TClass of object
     * @template TResult
     *
     * @param class-string<TClass>|(Closure(static, array<array-key, mixed>): TResult)|string $concrete
     * @return ($concrete is class-string<TClass> ? TClass : ($concrete is Closure ? TResult : mixed))
     *
     * @throws BindingResolutionException
     */
    public function build(Closure|string $concrete): mixed;

    /**
     * Instantiate a concrete instance with the given parameter overrides.
     *
     * Unlike make(), this always creates a fresh instance — it bypasses
     * bindings, aliases, and singleton/auto-singleton caching.
     *
     * @template TClass of object
     * @template TResult
     *
     * @param class-string<TClass>|(Closure(static, array<array-key, mixed>): TResult)|string $concrete
     * @param array<array-key, mixed> $parameters
     * @return ($concrete is class-string<TClass> ? TClass : ($concrete is Closure ? TResult : mixed))
     *
     * @throws BindingResolutionException
     */
    public function buildWith(Closure|string $concrete, array $parameters = []): mixed;

    /**
     * Resolve the contextual constructor parameters of a class within its build context.
     *
     * Pass the values to buildWith() as overrides so they are not resolved again. Variadic
     * parameters are skipped, because an override is passed as one argument; the container
     * resolves them when the class is built.
     *
     * @param class-string $concrete
     * @param null|list<string> $names the parameters to resolve, or null for every contextual parameter
     * @return array<string, mixed>
     *
     * @throws BindingResolutionException
     */
    public function resolveContextualParameters(string $concrete, ?array $names = null): array;

    /**
     * Call the given Closure / class@method and inject its dependencies.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function call(callable|string $callback, array $parameters = [], ?string $defaultMethod = null): mixed;

    /**
     * Determine if the given abstract type has been resolved.
     */
    public function resolved(string $abstract): bool;

    /**
     * Get the class name or closure object ID the container is currently resolving.
     */
    public function currentlyResolving(): int|string|null;

    /**
     * Register a new rebinding callback for an abstract type.
     */
    #[BootOnly(whenShared: true)]
    public function rebinding(string $abstract, Closure $callback): mixed;

    /**
     * Register a new before resolving callback.
     */
    #[BootOnly(whenShared: true)]
    public function beforeResolving(Closure|string $abstract, ?Closure $callback = null): void;

    /**
     * Register a new resolving callback.
     */
    #[BootOnly(whenShared: true)]
    public function resolving(Closure|string $abstract, ?Closure $callback = null): void;

    /**
     * Register a new after resolving callback.
     */
    #[BootOnly(whenShared: true)]
    public function afterResolving(Closure|string $abstract, ?Closure $callback = null): void;

    /**
     * Register a new after resolving attribute callback for all types.
     */
    #[BootOnly(whenShared: true)]
    public function afterResolvingAttribute(string $attribute, Closure $callback): void;
}
