<?php

declare(strict_types=1);

namespace Hypervel\View;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_merge;
use function call_user_func;
use function count;
use function in_array;
use function str_starts_with;

abstract class Component implements Transient
{
    /**
     * The properties / methods that should not be exposed to the component.
     *
     * @var array<int, string>
     */
    protected array $except = [];

    /**
     * The component alias name.
     */
    public ?string $componentName = null;

    /**
     * The component attributes.
     */
    public ?ComponentAttributeBag $attributes = null;

    /**
     * The component resolver callback.
     *
     * @var null|(Closure(string, array<string, mixed>): static)
     */
    protected static ?Closure $componentsResolver = null;

    /**
     * The cache of public property names, keyed by class.
     *
     * @var array<class-string, array<int, string>>
     */
    protected static array $propertyCache = [];

    /**
     * Whether each public method takes no arguments, or its reflection for a custom variable factory.
     *
     * @var array<class-string, array<string, bool|ReflectionMethod>>
     */
    protected static array $methodCache = [];

    /**
     * The cache of constructor parameters, keyed by class.
     *
     * @var array<class-string, array<int, string>>
     */
    protected static array $constructorParametersCache = [];

    /**
     * The cache of ignored parameter names.
     *
     * @var array<class-string, array<int, string>>
     */
    protected static array $ignoredParameterNames = [];

    /**
     * Return a view name for a file or a RawTemplate for inline Blade.
     */
    abstract public function render(): ViewContract|Htmlable|RawTemplate|Closure|string;

    /**
     * Resolve the component instance with the given data.
     *
     * @param array<string, mixed> $data
     */
    public static function resolve(array $data): static
    {
        if (static::$componentsResolver) {
            return call_user_func(static::$componentsResolver, static::class, $data);
        }

        $parameters = static::extractConstructorParameters();

        if ($parameters === []) {
            return new static;
        }

        foreach ($parameters as $name) {
            if (! array_key_exists($name, $data)) {
                // Components capture render state, so container resolution must always build a fresh instance.
                return Container::getInstance()->buildWith(static::class, $data);
            }
        }

        if (count($data) !== count($parameters)) {
            $data = array_intersect_key($data, array_flip($parameters));
        }

        return new static(...$data);
    }

    /**
     * Extract the constructor parameters for the component.
     *
     * @return array<int, string>
     */
    protected static function extractConstructorParameters(): array
    {
        if (! isset(static::$constructorParametersCache[static::class])) {
            $constructor = (new ReflectionClass(static::class))->getConstructor();
            $names = [];

            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $names[] = $parameter->name;
            }

            static::$constructorParametersCache[static::class] = $names;
        }

        return static::$constructorParametersCache[static::class];
    }

    /**
     * Get the data that should be supplied to the view.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        return array_merge($this->extractPublicProperties(), $this->extractPublicMethods());
    }

    /**
     * Extract the public properties for the component.
     *
     * @return array<string, mixed>
     */
    protected function extractPublicProperties(): array
    {
        $class = $this::class;

        if (! isset(static::$propertyCache[$class])) {
            $reflection = new ReflectionClass($this);
            $properties = [];

            foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if (! $property->isStatic() && ! $this->shouldIgnore($property->name)) {
                    $properties[] = $property->name;
                }
            }

            static::$propertyCache[$class] = $properties;
        }

        $values = [];

        foreach (static::$propertyCache[$class] as $property) {
            $values[$property] = $this->{$property};
        }

        return $values;
    }

    /**
     * Extract the public methods for the component.
     *
     * @return array<string, mixed>
     */
    protected function extractPublicMethods(): array
    {
        $class = $this::class;

        if (! isset(static::$methodCache[$class])) {
            $reflection = new ReflectionClass($this);
            $custom = $reflection->getMethod('createVariableFromMethod')->class !== self::class;
            $methods = [];

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (! $this->shouldIgnore($method->name)) {
                    $methods[$method->name] = $custom ? $method : $method->getNumberOfParameters() === 0;
                }
            }

            static::$methodCache[$class] = $methods;
        }

        $values = [];

        // A private helper here could shadow a public method of the same name on a component.
        foreach (static::$methodCache[$class] as $name => $method) {
            $values[$name] = match ($method) {
                true => $this->createInvokableVariable($name),
                false => $this->{$name}(...),
                default => $this->createVariableFromMethod($method),
            };
        }

        return $values;
    }

    /**
     * Create a callable variable from the given method.
     */
    protected function createVariableFromMethod(ReflectionMethod $method): mixed
    {
        return $method->getNumberOfParameters() === 0
            ? $this->createInvokableVariable($method->name)
            : $this->{$method->name}(...);
    }

    /**
     * Create an invokable, toStringable variable for the given component method.
     *
     * @return InvokableComponentVariable<mixed>
     */
    protected function createInvokableVariable(string $method): InvokableComponentVariable
    {
        return new InvokableComponentVariable($this->{$method}(...));
    }

    /**
     * Determine if the given property / method should be ignored.
     */
    protected function shouldIgnore(string $name): bool
    {
        return str_starts_with($name, '__')
               || in_array($name, $this->ignoredMethods());
    }

    /**
     * Get the methods that should be ignored.
     *
     * @return array<int, string>
     */
    protected function ignoredMethods(): array
    {
        return array_merge([
            'data',
            'render',
            'resolve',
            'shouldRender',
            'view',
            'withName',
            'withAttributes',
            'flushState',
            'forgetComponentsResolver',
            'ignoredParameterNames',
            'resolveComponentsUsing',
        ], $this->except);
    }

    /**
     * Set the component alias name.
     *
     * @return $this
     */
    public function withName(string $name): static
    {
        $this->componentName = $name;

        return $this;
    }

    /**
     * Set the extra attributes that the component should make available.
     *
     * @param array<string, mixed> $attributes
     * @return $this
     */
    public function withAttributes(array $attributes): static
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        $this->attributes->setAttributes($attributes);

        return $this;
    }

    /**
     * Get a new attribute bag instance.
     *
     * @param array<string, mixed> $attributes
     */
    protected function newAttributeBag(array $attributes = []): ComponentAttributeBag
    {
        return new ComponentAttributeBag($attributes);
    }

    /**
     * Determine if the component should be rendered.
     */
    public function shouldRender(): bool
    {
        return true;
    }

    /**
     * Get the evaluated view contents for the given view.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     */
    public function view(string $view, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        // @phpstan-ignore argument.type (the stub checks the caller's view name, but this method sees a plain string)
        return Container::getInstance()->make(Factory::class)->make($view, $data, $mergeData);
    }

    /**
     * Get the cached set of anonymous component constructor parameter names to exclude.
     *
     * @return array<int, string>
     */
    public static function ignoredParameterNames(): array
    {
        // Attribute filtering uses the declared constructor even when a subclass customizes resolution.
        return static::$ignoredParameterNames[static::class] ??= self::extractConstructorParameters();
    }

    /**
     * Forget the component's resolver callback.
     *
     * Clears the worker-wide resolver shared by every coroutine; next
     * component resolution falls back to default behavior.
     *
     * @internal
     */
    #[BootOrTestsOnly]
    public static function forgetComponentsResolver(): void
    {
        static::$componentsResolver = null;
    }

    /**
     * Set the callback that should be used to resolve components within views.
     *
     * The resolver persists in a static property for the worker lifetime
     * and runs on every subsequent component resolution.
     *
     * @param Closure(string $component, array<string, mixed> $data): static $resolver
     *
     * @internal
     */
    #[BootOnly]
    public static function resolveComponentsUsing(Closure $resolver): void
    {
        static::$componentsResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$constructorParametersCache = [];
        static::$methodCache = [];
        static::$propertyCache = [];
        static::$ignoredParameterNames = [];
        static::forgetComponentsResolver();
    }
}
