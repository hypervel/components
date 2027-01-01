<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers;

use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\View\Factory;
use Hypervel\Contracts\View\ViewCompilationException;
use Hypervel\Support\Str;
use Hypervel\View\AnonymousComponent;
use Hypervel\View\Component;
use Hypervel\View\ComponentAttributeBag;
use Hypervel\View\ViewFinderInterface;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

use function array_key_exists;
use function array_map;
use function class_exists;
use function explode;
use function implode;
use function ltrim;
use function preg_last_error_msg;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function str_contains;
use function str_starts_with;
use function substr;
use function ucfirst;
use function var_export;

class ComponentTagCompiler
{
    private const string ATTRIBUTE = <<<'REGEX'
        (?:
            \{\{\s*(?<bag>\$attributes[^}]*?)\s*\}\}
            | :\$(?<short>\w+)
            | @(?<directive>class|style)(?<arguments>\((?:(?>[^()]+)|(?&arguments))*\))
            | (?<attribute>[\w\-:.@%]+)(?:=(?<value>"[^"]*"|'[^']*'|[^\s'"=<>]+))?
        )
        REGEX;

    /** @internal Tag after the opening < or </, shared with source mapping and static analysis. */
    public const string TAG_PATTERN = '\s*x[-:](?<tag>[\w\-:.]+)
        (?<attributes>(?:\s+' . self::ATTRIBUTE . ')*)
        \s*(?:(?<selfClose>/)>|(?<![/=\-])>)';

    /** @internal */
    public const string SLOT_PATTERN = '/^slot(?::(\w+(?:-\w+)*))?$/D';

    protected string $namespace;

    /** @var array<string, string> */
    private array $componentClasses = [];

    /**
     * @param array<string, string> $aliases
     * @param array<string, string> $namespaces
     */
    public function __construct(
        protected readonly array $aliases,
        protected readonly array $namespaces,
        protected readonly BladeCompiler $blade,
    ) {
    }

    /** @internal Compile tags in source order so quoted values are never scanned as tags. */
    public function compile(string $value): string
    {
        $pattern = '~<(?<closing>/?)' . self::TAG_PATTERN . '~x';

        $depth = 0;
        $prefix = CompilationState::current()->prefix;

        return preg_replace_callback($pattern, function (array $match) use (&$depth, $prefix): string {
            $closing = $match['closing'] !== '';
            $selfClosing = isset($match['selfClose']);
            $tag = $match['tag'];

            if (preg_match(self::SLOT_PATTERN, $tag, $slot)) {
                if ($selfClosing) {
                    throw new ViewCompilationException('Use a closing tag for a slot.');
                }
                if ($closing) {
                    return '<?php $__env->endSlot(); ?>';
                }

                $attributes = $this->getAttributesFromAttributeString($match['attributes']);
                if (isset($slot[1])) {
                    $name = var_export(str_contains($slot[1], '-') ? Str::camel($slot[1]) : $slot[1], true);
                } else {
                    $name = $attributes['name'] ?? "'slot'";
                    unset($attributes['name']);
                }

                return "<?php \$__env->slot({$name}, null, [" . $this->attributesToString($attributes) . ']); ?>';
            }

            $output = '';
            if (! $closing) {
                $expression = $this->componentString($tag, $this->getAttributesFromAttributeString($match['attributes']));
                $index = $prefix . ++$depth;
                $output = "<?php \$__componentOriginal{$index} = \$component ?? null; ?>
<?php \$component = {$expression}; ?>
<?php if (\$component->shouldRender()): ?>
<?php \$__env->startComponent(\$component->render(), \$component->data()); ?>";
            }

            if ($closing || $selfClosing) {
                if ($depth === 0) {
                    throw new ViewCompilationException("Unexpected component closing tag [{$tag}].");
                }
                $index = $prefix . $depth--;
                $output .= "<?php echo \$__env->renderComponent(); ?>
<?php endif; ?>
<?php \$component = \$__componentOriginal{$index}; unset(\$__componentOriginal{$index}); ?>";
            }

            return $output;
        }, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Compile the Blade component string for the given component and attributes.
     *
     * @param array<string, string> $attributes
     *
     * @throws InvalidArgumentException
     */
    protected function componentString(string $component, array $attributes): string
    {
        $class = $this->componentClass($component);

        $parameters = [];
        $data = [];
        if (class_exists($class)) {
            $constructor = (new ReflectionClass($class))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $parameters[$parameter->name] = true;
            }

            foreach ($attributes as $key => $value) {
                $name = Str::camel($key);
                if (isset($parameters[$name])) {
                    $data[$name] = $value;
                    unset($attributes[$key]);
                }
            }
        } else {
            // Markdown renders mail components through a cloned view factory.
            $data['view'] = str_starts_with($component, 'mail::')
                ? "\$__env->make('{$component}')"
                : var_export($class, true);
            $class = AnonymousComponent::class;
        }

        $class = '\\' . ltrim($class, '\\');
        $arguments = $this->attributesToString($data);
        $bag = $attributes['attributes'] ?? null;
        unset($attributes['attributes']);
        $extras = $this->attributesToString($attributes);

        if ($bag === null) {
            return "{$class}::resolve([{$arguments}])->withName('{$component}')->withAttributes([{$extras}])";
        }

        foreach ($parameters as $name => $unused) {
            $parameters[$name] = "'" . Str::kebab($name) . "'";
        }

        $names = $this->attributesToString($parameters);

        return "\\Hypervel\\View\\Compilers\\ComponentTagCompiler::resolveWithBag({$class}::class, '{$component}', [{$arguments}], [{$extras}], {$bag}, [{$names}])";
    }

    /**
     * @internal
     * @param class-string<Component> $class
     * @param array<string, mixed> $data
     * @param array<string, mixed> $attributes
     * @param array<string, string> $parameters
     */
    public static function resolveWithBag(string $class, string $component, array $data, array $attributes, ?ComponentAttributeBag $bag, array $parameters): Component
    {
        if ($bag !== null) {
            $forwarded = $bag->all();
            foreach ($parameters as $name => $kebab) {
                if (! array_key_exists($name, $data)) {
                    if (array_key_exists($name, $forwarded)) {
                        $data[$name] = $forwarded[$name];
                    } elseif (array_key_exists($kebab, $forwarded)) {
                        $data[$name] = $forwarded[$kebab];
                    }
                }

                unset($forwarded[$name], $forwarded[$kebab]);
            }

            foreach ($attributes as $name => $value) {
                if ($name !== 'class' && $name !== 'style') {
                    unset($forwarded[$name], $forwarded[Str::camel($name)], $forwarded[Str::kebab($name)]);
                }
            }

            $attributes['attributes'] = new ComponentAttributeBag($forwarded);
        }

        return $class::resolve($data)->withName($component)->withAttributes($attributes);
    }

    /**
     * Get the component class for a given component alias.
     *
     * @throws InvalidArgumentException
     */
    public function componentClass(string $component): string
    {
        if (isset($this->componentClasses[$component])) {
            return $this->componentClasses[$component];
        }

        if (isset($this->aliases[$component])) {
            if (class_exists($alias = $this->aliases[$component])) {
                return $this->componentClasses[$component] = $alias;
            }

            if (Container::getInstance()->make(Factory::class)->exists($alias)) {
                return $this->componentClasses[$component] = $alias;
            }

            throw new InvalidArgumentException(
                "Unable to locate class or view [{$alias}] for component [{$component}]."
            );
        }

        if ($class = $this->findClassByComponent($component)) {
            return $this->componentClasses[$component] = $class;
        }

        if (class_exists($class = $this->guessClassName($component))) {
            return $this->componentClasses[$component] = $class;
        }

        if (class_exists($class = $class . '\\' . Str::afterLast($class, '\\'))) {
            return $this->componentClasses[$component] = $class;
        }

        $viewFactory = Container::getInstance()->make(Factory::class);
        $guess = $this->guessAnonymousComponentUsingNamespaces($viewFactory, $component)
            ?? $this->guessAnonymousComponentUsingPaths($viewFactory, $component);
        if ($guess !== null) {
            return $this->componentClasses[$component] = $guess;
        }

        if (Str::startsWith($component, 'mail::')) {
            return $component;
        }

        throw new InvalidArgumentException(
            "Unable to locate a class or view for component [{$component}]."
        );
    }

    /**
     * Attempt to find an anonymous component using the registered anonymous component paths.
     */
    protected function guessAnonymousComponentUsingPaths(Factory $viewFactory, string $component): ?string
    {
        $delimiter = ViewFinderInterface::HINT_PATH_DELIMITER;

        $qualified = str_contains($component, $delimiter);
        $name = $qualified ? Str::after($component, $delimiter) : $component;
        foreach ($this->blade->getAnonymousComponentPaths() as $path) {
            if ($qualified && ! str_starts_with($component, $path['prefix'] . $delimiter)) {
                continue;
            }

            $view = $this->findAnonymousView($viewFactory, $path['prefixHash'] . $delimiter . $name);
            if ($view !== null) {
                return $view;
            }
        }

        return null;
    }

    protected function guessAnonymousComponentUsingNamespaces(Factory $viewFactory, string $component): ?string
    {
        $view = $this->findAnonymousView($viewFactory, $this->guessViewName($component));
        if ($view !== null) {
            return $view;
        }

        foreach ($this->blade->getAnonymousComponentNamespaces() as $prefix => $directory) {
            if (str_starts_with($component, $prefix . '::')) {
                $name = Str::after($component, $prefix . '::');
                $view = $this->findAnonymousView($viewFactory, $this->guessViewName($name, $directory));
                if ($view !== null) {
                    return $view;
                }
            }
        }

        return null;
    }

    private function findAnonymousView(Factory $factory, string $view): ?string
    {
        if ($factory->exists($view)) {
            return $view;
        }

        if ($factory->exists($view . '.index')) {
            return $view . '.index';
        }

        $nested = $view . '.' . Str::afterLast(Str::afterLast($view, '.'), ':');

        return $factory->exists($nested) ? $nested : null;
    }

    /**
     * Find the class for the given component using the registered namespaces.
     */
    public function findClassByComponent(string $component): ?string
    {
        $segments = explode('::', $component);

        $prefix = $segments[0];

        if (! isset($this->namespaces[$prefix], $segments[1])) {
            return null;
        }

        if (class_exists($class = $this->namespaces[$prefix] . '\\' . $this->formatClassName($segments[1]))) {
            return $class;
        }

        if (class_exists($class = $class . '\\' . Str::afterLast($class, '\\'))) {
            return $class;
        }

        return null;
    }

    /**
     * Guess the class name for the given component.
     */
    public function guessClassName(string $component): string
    {
        $namespace = $this->getNamespace();

        $class = $this->formatClassName($component);

        return $namespace . 'View\Components\\' . $class;
    }

    /**
     * Get the application namespace.
     */
    protected function getNamespace(): string
    {
        if (isset($this->namespace)) {
            return $this->namespace;
        }

        return $this->namespace = Container::getInstance()
            ->make(Application::class)
            ->getNamespace();
    }

    /**
     * Format the class name for the given component.
     */
    public function formatClassName(string $component): string
    {
        $componentPieces = array_map(function ($componentPiece) {
            return ucfirst(Str::camel($componentPiece));
        }, explode('.', $component));

        return implode('\\', $componentPieces);
    }

    /**
     * Guess the view name for the given component.
     */
    public function guessViewName(string $name, string $prefix = 'components.'): string
    {
        if (! Str::endsWith($prefix, '.')) {
            $prefix .= '.';
        }

        $delimiter = ViewFinderInterface::HINT_PATH_DELIMITER;

        if (str_contains($name, $delimiter)) {
            return Str::replaceFirst($delimiter, $delimiter . $prefix, $name);
        }

        return $prefix . $name;
    }

    /**
     * Get an array of attributes from the given attribute string.
     *
     * @return array<string, string>
     */
    protected function getAttributesFromAttributeString(string $attributeString): array
    {
        if (preg_match_all('~' . self::ATTRIBUTE . '~x', $attributeString, $matches, PREG_SET_ORDER) === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        $attributes = [];
        foreach ($matches as $match) {
            if ($match['bag'] !== '') {
                $name = 'attributes';
                $value = $match['bag'];
            } elseif ($match['short'] !== '') {
                $name = $match['short'];
                $value = '$' . $name;
            } elseif ($match['directive'] !== '') {
                $name = $match['directive'];
                $method = $name === 'class' ? 'toCssClasses' : 'toCssStyles';
                $value = "\\Hypervel\\Support\\Arr::{$method}{$match['arguments']}";
            } else {
                $name = $match['attribute'];
                $bound = str_starts_with($name, 'bind:') || (str_starts_with($name, ':') && ! str_starts_with($name, '::'));
                $value = 'true';
                if (isset($match['value'])) {
                    $value = $this->stripQuotes($match['value']);
                    if (! $bound) {
                        $value = $this->blade->attributeExpression($value);
                    }
                }

                if (str_starts_with($name, 'bind:')) {
                    $name = substr($name, 5);
                } elseif (str_starts_with($name, ':')) {
                    $name = substr($name, 1);
                }
            }

            if ($name === 'attributes' && isset($attributes[$name])) {
                throw new ViewCompilationException('Forward a single attribute bag per tag.');
            }

            $attributes[$name] = $value;
        }

        return $attributes;
    }

    /** @param array<string, string> $attributes */
    private function attributesToString(array $attributes): string
    {
        $pairs = [];
        foreach ($attributes as $name => $expression) {
            $pairs[] = "'{$name}' => {$expression}";
        }

        return implode(',', $pairs);
    }

    /**
     * Strip any quotes from the given string.
     */
    public function stripQuotes(string $value): string
    {
        return Str::startsWith($value, ['"', '\''])
            ? substr($value, 1, -1)
            : $value;
    }
}
