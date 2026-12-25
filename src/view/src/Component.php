<?php

declare(strict_types=1);

namespace Hypervel\View;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_merge;
use function basename;
use function call_user_func;
use function count;
use function dirname;
use function hash;
use function in_array;
use function is_null;
use function sprintf;
use function str_starts_with;
use function strlen;

abstract class Component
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
     * The view factory instance, if any.
     */
    protected static ?Factory $factory = null;

    /**
     * The component resolver callback.
     *
     * @var null|(Closure(string, array<string, mixed>): static)
     */
    protected static ?Closure $componentsResolver = null;

    /**
     * The cache of blade view names, keyed by contents.
     *
     * Content-addressed mappings remain worker-cached so stable and finite variants stay warm.
     *
     * @var array<string, string>
     */
    protected static array $bladeViewCache = [];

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
     * The cache of blade view names for raw templates, keyed by template.
     *
     * @var array<string, string>
     */
    protected static array $rawTemplateViewCache = [];

    /**
     * The contents of the generated inline view source files, keyed by file name.
     *
     * @var array<string, string>
     */
    protected static array $inlineViewSources = [];

    /**
     * Get the view / view contents that represent the component.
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
     * Resolve the Blade view or view file that should be used when rendering the component.
     */
    public function resolveView(): ViewContract|Htmlable|Closure|string
    {
        $view = $this->render();

        if ($view instanceof ViewContract) {
            return $view;
        }

        if ($view instanceof Htmlable) {
            return $view;
        }

        // Unlike Laravel, a resolver closure is built only when render() returns a closure.
        if ($view instanceof Closure) {
            return function (array $data = []) use ($view) {
                $view = $view($data);

                if ($view instanceof ViewContract) {
                    return $view;
                }

                return $view instanceof RawTemplate
                    ? $this->createBladeViewFromRawTemplate($view)
                    : $this->extractBladeViewFromString($view);
            };
        }

        return $view instanceof RawTemplate
            ? $this->createBladeViewFromRawTemplate($view)
            : $this->extractBladeViewFromString($view);
    }

    /**
     * Resolve and cache the Blade view for the given component string.
     */
    protected function extractBladeViewFromString(string $contents): string
    {
        $key = static::bladeViewCacheKey($contents);

        if (isset(static::$bladeViewCache[$key])) {
            return static::$bladeViewCache[$key];
        }

        if ($this->factory()->exists($contents)) {
            return static::$bladeViewCache[$key] = $contents;
        }

        return static::$bladeViewCache[$key] = $this->createBladeViewFromString($this->factory(), $contents);
    }

    /**
     * Create a Blade view from the given raw template.
     */
    protected function createBladeViewFromRawTemplate(RawTemplate $template): string
    {
        return static::$rawTemplateViewCache[static::bladeViewCacheKey($template->template)] ??= $this->createBladeViewFromString(
            $this->factory(),
            $template->template
        );
    }

    /**
     * Get the cache key for the given Blade view contents.
     */
    protected static function bladeViewCacheKey(string $contents): string
    {
        return hash('xxh128', sprintf('%s::%s', static::class, $contents));
    }

    /**
     * Create a Blade view with the raw component string content.
     */
    protected function createBladeViewFromString(Factory $factory, string $contents): string
    {
        $container = Container::getInstance();
        $files = $container->make(Filesystem::class);
        $directory = $container->make('config')->string('view.compiled');
        $name = hash('xxh128', $contents);
        $viewFile = $directory . '/' . $name . '.blade.php';

        $factory->replaceNamespace('__components', $directory);

        if (! $files->exists($viewFile) || $files->size($viewFile) !== strlen($contents)) {
            $files->ensureDirectoryExists($directory);
            $files->replace($viewFile, $contents);
        }

        static::$inlineViewSources[$name] = $contents;

        return '__components::' . $name;
    }

    /**
     * Write a generated inline view source file again and return its contents.
     *
     * The view name of an inline template is cached for the worker, but the "view:clear"
     * command deletes the generated file from another process.
     *
     * @internal
     */
    public static function restoreInlineViewSource(string $path): ?string
    {
        $contents = static::$inlineViewSources[basename($path, '.blade.php')] ?? null;

        if ($contents !== null) {
            $files = Container::getInstance()->make(Filesystem::class);
            $files->ensureDirectoryExists(dirname($path));
            $files->replace($path, $contents);
        }

        return $contents;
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
            'resolveView',
            'shouldRender',
            'view',
            'withName',
            'withAttributes',
            'flushCache',
            'flushState',
            'forgetBladeView',
            'forgetFactory',
            'forgetComponentsResolver',
            'ignoredParameterNames',
            'resolveComponentsUsing',
            'restoreInlineViewSource',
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
        return $this->factory()->make($view, $data, $mergeData);
    }

    /**
     * Get the view factory instance.
     */
    protected function factory(): Factory
    {
        if (is_null(static::$factory)) {
            static::$factory = Container::getInstance()->make(Factory::class);
        }

        return static::$factory;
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
     * Flush the component's cached state.
     *
     * Clears the worker-wide reflection and view caches shared by every
     * coroutine; next render rebuilds them. The view:clear command owns runtime
     * invalidation.
     */
    public static function flushCache(): void
    {
        static::$bladeViewCache = [];
        static::$rawTemplateViewCache = [];
        static::$inlineViewSources = [];
        static::$constructorParametersCache = [];
        static::$methodCache = [];
        static::$propertyCache = [];
        static::$ignoredParameterNames = [];
    }

    /**
     * Forget the cached Blade view name for the given contents.
     *
     * @internal
     */
    public static function forgetBladeView(string $contents): void
    {
        unset(
            static::$bladeViewCache[static::bladeViewCacheKey($contents)],
            static::$inlineViewSources[hash('xxh128', $contents)],
        );
    }

    /**
     * Forget the component's factory instance.
     *
     * Clears the worker-wide ViewFactory reference shared by every coroutine;
     * next render re-resolves it from the container.
     */
    #[BootOrTestsOnly]
    public static function forgetFactory(): void
    {
        static::$factory = null;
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
        static::flushCache();
        static::forgetFactory();
        static::forgetComponentsResolver();
    }
}
