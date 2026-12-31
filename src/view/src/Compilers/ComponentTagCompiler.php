<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\View\Factory;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\View\AnonymousComponent;
use Hypervel\View\DynamicComponent;
use Hypervel\View\ViewFinderInterface;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

use function array_map;
use function array_merge;
use function class_exists;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_numeric;
use function preg_last_error_msg;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;
use function sys_get_temp_dir;
use function token_get_all;
use function ucfirst;

class ComponentTagCompiler
{
    /**
     * The "bind:" attributes that have been compiled for the current component.
     */
    protected const string BOUND_ATTRIBUTES_CONTEXT_KEY = '__view.bound_attributes';

    /**
     * The Blade compiler instance.
     */
    protected BladeCompiler $blade;

    /**
     * The application namespace.
     */
    protected string $namespace;

    /** @var array<string, string> */
    private array $componentClasses = [];

    /**
     * Create a new component tag compiler.
     *
     * @param array<string, string> $aliases
     * @param array<string, string> $namespaces
     */
    public function __construct(
        protected array $aliases = [],
        protected array $namespaces = [],
        ?BladeCompiler $blade = null
    ) {
        $this->blade = $blade ?: new BladeCompiler(new Filesystem, sys_get_temp_dir());
    }

    /**
     * Compile the component and slot tags within the given string.
     */
    public function compile(string $value): string
    {
        $value = $this->compileSlots($value);

        return $this->compileTags($value);
    }

    /**
     * Compile the tags within the given string.
     *
     * @throws InvalidArgumentException
     */
    public function compileTags(string $value): string
    {
        $value = $this->compileSelfClosingTags($value);
        $value = $this->compileOpeningTags($value);
        return $this->compileClosingTags($value);
    }

    /**
     * Compile the opening tags within the given string.
     *
     * @throws InvalidArgumentException
     */
    protected function compileOpeningTags(string $value): string
    {
        $pattern = "/
            <
                \\s*
                x[-\\:]([\\w\\-\\:\\.]*)
                (?<attributes>
                    (?:
                        \\s+
                        (?:
                            (?:
                                @(?:class)(\\( (?: (?>[^()]+) | (?-1) )* \\))
                            )
                            |
                            (?:
                                @(?:style)(\\( (?: (?>[^()]+) | (?-1) )* \\))
                            )
                            |
                            (?:
                                \\{\\{\\s*\\\$attributes(?:[^}]+?)?\\s*\\}\\}
                            )
                            |
                            (?:
                                (\\:\\\$)(\\w+)
                            )
                            |
                            (?:
                                [\\w\\-:.@%]+
                                (
                                    =
                                    (?:
                                        \\\"[^\\\"]*\\\"
                                        |
                                        \\'[^\\']*\\'
                                        |
                                        [^\\'\\\"=<>]+
                                    )
                                )?
                            )
                        )
                    )*
                    \\s*
                )
                (?<![\\/=\\-])
            >
        /x";

        return preg_replace_callback($pattern, function (array $matches) {
            $this->clearBoundAttributes();

            $attributes = $this->getAttributesFromAttributeString($matches['attributes']);

            return $this->componentString($matches[1], $attributes);
        }, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Clear the bound attributes for the current component.
     */
    protected function clearBoundAttributes(): void
    {
        CoroutineContext::set(self::BOUND_ATTRIBUTES_CONTEXT_KEY, []);
    }

    /**
     * Set a bound attribute for the current component.
     */
    protected function setBoundAttribute(string $attribute): void
    {
        $boundAttributes = CoroutineContext::get(self::BOUND_ATTRIBUTES_CONTEXT_KEY, []);
        $boundAttributes[$attribute] = true;
        CoroutineContext::set(self::BOUND_ATTRIBUTES_CONTEXT_KEY, $boundAttributes);
    }

    /**
     * Get the bound attributes for the current component.
     *
     * @return array<string, true>
     */
    protected function getBoundAttributes(): array
    {
        return CoroutineContext::get(self::BOUND_ATTRIBUTES_CONTEXT_KEY, []);
    }

    /**
     * Compile the self-closing tags within the given string.
     *
     * @throws InvalidArgumentException
     */
    protected function compileSelfClosingTags(string $value): string
    {
        $pattern = "/
            <
                \\s*
                x[-\\:]([\\w\\-\\:\\.]*)
                \\s*
                (?<attributes>
                    (?:
                        \\s+
                        (?:
                            (?:
                                @(?:class)(\\( (?: (?>[^()]+) | (?-1) )* \\))
                            )
                            |
                            (?:
                                @(?:style)(\\( (?: (?>[^()]+) | (?-1) )* \\))
                            )
                            |
                            (?:
                                \\{\\{\\s*\\\$attributes(?:[^}]+?)?\\s*\\}\\}
                            )
                            |
                            (?:
                                (\\:\\\$)(\\w+)
                            )
                            |
                            (?:
                                [\\w\\-:.@%]+
                                (
                                    =
                                    (?:
                                        \\\"[^\\\"]*\\\"
                                        |
                                        \\'[^\\']*\\'
                                        |
                                        [^\\'\\\"=<>]+
                                    )
                                )?
                            )
                        )
                    )*
                    \\s*
                )
            \\/>
        /x";

        return preg_replace_callback($pattern, function (array $matches) {
            $this->clearBoundAttributes();

            $attributes = $this->getAttributesFromAttributeString($matches['attributes']);

            return $this->componentString($matches[1], $attributes) . "\n@endComponentClass##END-COMPONENT-CLASS##";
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

        [$data, $attributes] = $this->partitionDataAndAttributes($class, $attributes);

        $data = $data->mapWithKeys(function ($value, $key) {
            return [Str::camel($key) => $value];
        });

        // If the component doesn't exist as a class, we'll assume it's a class-less
        // component and pass the component as a view parameter to the data so it
        // can be accessed within the component and we can render out the view.
        if (! class_exists($class)) {
            // Markdown renders mail components through cloned view factories, so
            // mail:: tags must resolve through the current $__env, not the singleton.
            $view = Str::startsWith($component, 'mail::')
                ? "\$__env->make('{$component}')"
                : "'{$class}'";

            $parameters = [
                'view' => $view,
                'data' => '[' . $this->attributesToString($data->all(), escapeBound: false) . ']',
            ];

            $class = AnonymousComponent::class;
        } else {
            $parameters = $data->all();
        }

        $escapeAttributes = $class !== DynamicComponent::class;

        $bound = $this->getBoundAttributes();

        $boundAttributes = $escapeAttributes ? '' : '<?php $component->withBoundAttributes([' . $attributes->keys()
            ->filter(fn ($key) => isset($bound[$key]))
            ->map(fn ($key) => "'{$key}'")
            ->implode(',') . ']); ?>
';

        return "##BEGIN-COMPONENT-CLASS##@component('{$class}', '{$component}', [" . $this->attributesToString($parameters, escapeBound: false) . '])
<?php if (isset($attributes) && $attributes instanceof Hypervel\View\ComponentAttributeBag): ?>
<?php $attributes = $attributes->except(\\' . $class . '::ignoredParameterNames()); ?>
<?php endif; ?>
' . $boundAttributes . '<?php $component->withAttributes([' . $this->attributesToString($attributes->all(), $escapeAttributes) . ']); ?>';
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

        $viewFactory = Container::getInstance()->make(Factory::class);

        if (isset($this->aliases[$component])) {
            if (class_exists($alias = $this->aliases[$component])) {
                return $this->componentClasses[$component] = $alias;
            }

            if ($viewFactory->exists($alias)) {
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

        if (! is_null($guess = $this->guessAnonymousComponentUsingNamespaces($viewFactory, $component))
            || ! is_null($guess = $this->guessAnonymousComponentUsingPaths($viewFactory, $component))) {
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

        foreach ($this->blade->getAnonymousComponentPaths() as $path) {
            try {
                if (str_contains($component, $delimiter)
                    && ! str_starts_with($component, $path['prefix'] . $delimiter)) {
                    continue;
                }

                $formattedComponent = str_starts_with($component, $path['prefix'] . $delimiter)
                    ? Str::after($component, $delimiter)
                    : $component;

                if (! is_null($guess = match (true) {
                    $viewFactory->exists($guess = $path['prefixHash'] . $delimiter . $formattedComponent) => $guess,
                    $viewFactory->exists($guess = $path['prefixHash'] . $delimiter . $formattedComponent . '.index') => $guess,
                    $viewFactory->exists($guess = $path['prefixHash'] . $delimiter . $formattedComponent . '.' . Str::afterLast($formattedComponent, '.')) => $guess,
                    default => null,
                })) {
                    return $guess;
                }
            } catch (InvalidArgumentException) {
            }
        }

        return null;
    }

    /**
     * Attempt to find an anonymous component using the registered anonymous component namespaces.
     */
    protected function guessAnonymousComponentUsingNamespaces(Factory $viewFactory, string $component): ?string
    {
        return (new Collection($this->blade->getAnonymousComponentNamespaces()))
            ->filter(function ($directory, $prefix) use ($component) {
                return Str::startsWith($component, $prefix . '::');
            })
            ->prepend('components', $component)
            ->reduce(function ($carry, $directory, $prefix) use ($component, $viewFactory) {
                if (! is_null($carry)) {
                    return $carry;
                }

                $componentName = Str::after($component, $prefix . '::');

                if ($viewFactory->exists($view = $this->guessViewName($componentName, $directory))) {
                    return $view;
                }

                if ($viewFactory->exists($view = $this->guessViewName($componentName, $directory) . '.index')) {
                    return $view;
                }

                $lastViewSegment = Str::afterLast(Str::afterLast($componentName, '.'), ':');

                if ($viewFactory->exists($view = $this->guessViewName($componentName, $directory) . '.' . $lastViewSegment)) {
                    return $view;
                }
            });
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
     * Partition the data and extra attributes from the given array of attributes.
     *
     * @template TValue
     *
     * @param array<string, TValue> $attributes
     * @return array{Collection<string, TValue>, Collection<string, TValue>}
     */
    public function partitionDataAndAttributes(string $class, array $attributes): array
    {
        // If the class doesn't exist, we'll assume it is a class-less component and
        // return all of the attributes as both data and attributes since we have
        // no way to partition them. The user can exclude attributes manually.
        if (! class_exists($class)) {
            return [new Collection($attributes), new Collection($attributes)];
        }

        $constructor = (new ReflectionClass($class))->getConstructor();

        $parameterNames = $constructor
            ? (new Collection($constructor->getParameters()))->map(fn ($parameter) => $parameter->getName())->all()
            : [];

        [$data, $extra] = Arr::partition(
            $attributes,
            fn ($value, $key) => in_array(Str::camel($key), $parameterNames),
        );

        return [new Collection($data), new Collection($extra)];
    }

    /**
     * Compile the closing tags within the given string.
     */
    protected function compileClosingTags(string $value): string
    {
        return preg_replace('/<\/\s*x[-\:][\w\-\:\.]*\s*>/', ' @endComponentClass##END-COMPONENT-CLASS##', $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Compile the slot tags within the given string.
     */
    public function compileSlots(string $value): string
    {
        $pattern = "/
            <
                \\s*
                x[\\-\\:]slot
                (?:\\:(?<inlineName>\\w+(?:-\\w+)*))?
                (?:\\s+name=(?<name>(\"[^\"]+\"|\\\\'[^\\\\']+\\\\'|[^\\s>]+)))?
                (?:\\s+\\:name=(?<boundName>(\"[^\"]+\"|\\\\'[^\\\\']+\\\\'|[^\\s>]+)))?
                (?<attributes>
                    (?:
                        \\s+
                        (?:
                            (?:
                                @(?:class)(\\( (?: (?>[^()]+) | (?-1) )* \\))
                            )
                            |
                            (?:
                                @(?:style)(\\( (?: (?>[^()]+) | (?-1) )* \\))
                            )
                            |
                            (?:
                                \\{\\{\\s*\\\$attributes(?:[^}]+?)?\\s*\\}\\}
                            )
                            |
                            (?:
                                [\\w\\-:.@]+
                                (
                                    =
                                    (?:
                                        \\\"[^\\\"]*\\\"
                                        |
                                        \\'[^\\']*\\'
                                        |
                                        [^\\'\\\"=<>]+
                                    )
                                )?
                            )
                        )
                    )*
                    \\s*
                )
                (?<![\\/=\\-])
            >
        /x";

        $value = preg_replace_callback($pattern, function ($matches) {
            $name = $this->stripQuotes(
                $matches['inlineName'] ?: $matches['name'] ?: $matches['boundName']
            ) ?: "'slot'";

            if (Str::contains($name, '-') && ! empty($matches['inlineName'])) {
                $name = Str::camel($name);
            }

            // If the name was given as a simple string, we will wrap it in quotes as if it was bound for convenience...
            if (! empty($matches['inlineName']) || ! empty($matches['name'])) {
                $name = "'{$name}'";
            }

            $this->clearBoundAttributes();

            $attributes = $this->getAttributesFromAttributeString($matches['attributes']);

            // If an inline name was provided and a name or bound name was *also* provided, we will assume the name should be an attribute...
            if (! empty($matches['inlineName']) && (! empty($matches['name']) || ! empty($matches['boundName']))) {
                $attributes = ! empty($matches['name'])
                    ? array_merge($attributes, $this->getAttributesFromAttributeString('name=' . $matches['name']))
                    : array_merge($attributes, $this->getAttributesFromAttributeString(':name=' . $matches['boundName']));
            }

            return " @slot({$name}, null, [" . $this->attributesToString($attributes) . ']) ';
        }, $value) ?? throw new RuntimeException(preg_last_error_msg());

        return preg_replace('/<\/\s*x[\-\:]slot[^>]*>/', ' @endslot', $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Get an array of attributes from the given attribute string.
     *
     * @return array<string, string>
     */
    protected function getAttributesFromAttributeString(string $attributeString): array
    {
        $attributeString = $this->parseShortAttributeSyntax($attributeString);
        $attributeString = $this->parseAttributeBag($attributeString);
        $attributeString = $this->parseComponentTagClassStatements($attributeString);
        $attributeString = $this->parseComponentTagStyleStatements($attributeString);
        $attributeString = $this->parseBindAttributes($attributeString);

        $pattern = '/
            (?<attribute>[\w\-:.@%]+)
            (
                =
                (?<value>
                    (
                        \"[^\"]+\"
                        |
                        \\\'[^\\\']+\\\'
                        |
                        [^\s>]+
                    )
                )
            )?
        /x';

        if (! preg_match_all($pattern, $attributeString, $matches, PREG_SET_ORDER)) {
            return [];
        }

        return (new Collection($matches))->mapWithKeys(function ($match) {
            $attribute = $match['attribute'];
            $value = $match['value'] ?? null;

            if (is_null($value)) {
                $value = 'true';

                $attribute = Str::start($attribute, 'bind:');
            }

            $value = $this->stripQuotes($value);

            if (str_starts_with($attribute, 'bind:')) {
                $attribute = Str::after($attribute, 'bind:');

                $this->setBoundAttribute($attribute);
            } else {
                $value = "'" . $this->compileAttributeEchos($value) . "'";
            }

            if (str_starts_with($attribute, '::')) {
                $attribute = substr($attribute, 1);
            }

            return [$attribute => $value];
        })->all();
    }

    /**
     * Parses a short attribute syntax like :$foo into a fully-qualified syntax like :foo="$foo".
     */
    protected function parseShortAttributeSyntax(string $value): string
    {
        $pattern = '/\s\:\$(\w+)/x';

        return preg_replace_callback($pattern, function (array $matches) {
            return " :{$matches[1]}=\"\${$matches[1]}\"";
        }, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Parse the attribute bag in a given attribute string into its fully-qualified syntax.
     */
    protected function parseAttributeBag(string $attributeString): string
    {
        $pattern = '/
            (?:^|\s+)                                        # start of the string or whitespace between attributes
            \{\{\s*(\$attributes(?:[^}]+?(?<!\s))?)\s*\}\} # exact match of attributes variable being echoed
        /x';

        return preg_replace($pattern, ' :attributes="$1"', $attributeString) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Parse @class statements in a given attribute string into their fully-qualified syntax.
     */
    protected function parseComponentTagClassStatements(string $attributeString): string
    {
        return preg_replace_callback(
            '/@(class)(\( ( (?>[^()]+) | (?2) )* \))/x',
            function ($match) {
                if ($match[1] === 'class') {
                    $match[2] = str_replace('"', "'", $match[2]);

                    return ":class=\"\\Hypervel\\Support\\Arr::toCssClasses{$match[2]}\"";
                }

                return $match[0];
            },
            $attributeString
        ) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Parse @style statements in a given attribute string into their fully-qualified syntax.
     */
    protected function parseComponentTagStyleStatements(string $attributeString): string
    {
        return preg_replace_callback(
            '/@(style)(\( ( (?>[^()]+) | (?2) )* \))/x',
            function ($match) {
                if ($match[1] === 'style') {
                    $match[2] = str_replace('"', "'", $match[2]);

                    return ":style=\"\\Hypervel\\Support\\Arr::toCssStyles{$match[2]}\"";
                }

                return $match[0];
            },
            $attributeString
        ) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Parse the "bind" attributes in a given attribute string into their fully-qualified syntax.
     */
    protected function parseBindAttributes(string $attributeString): string
    {
        $pattern = '/
            (?:^|\s+)     # start of the string or whitespace between attributes
            :(?!:)        # attribute needs to start with a single colon
            ([\w\-:.@]+)  # match the actual attribute name
            =             # only match attributes that have a value
        /xm';

        return preg_replace($pattern, ' bind:$1=', $attributeString) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Compile any Blade echo statements that are present in the attribute string.
     *
     * These echo statements need to be converted to string concatenation statements.
     */
    protected function compileAttributeEchos(string $attributeString): string
    {
        $value = $this->blade->compileEchos($attributeString);

        $value = $this->escapeSingleQuotesOutsideOfPhpBlocks($value);

        $value = str_replace('<?php echo ', '\'.', $value);
        return str_replace('; ?>', '.\'', $value);
    }

    /**
     * Escape the single quotes in the given string that are outside of PHP blocks.
     */
    protected function escapeSingleQuotesOutsideOfPhpBlocks(string $value): string
    {
        return (new Collection(token_get_all($value)))->map(function ($token) {
            if (! is_array($token)) {
                return $token;
            }

            return $token[0] === T_INLINE_HTML
                ? str_replace("'", "\\'", $token[1])
                : $token[1];
        })->implode('');
    }

    /**
     * Convert an array of attributes to a string.
     *
     * @param array<string, string> $attributes
     */
    protected function attributesToString(array $attributes, bool $escapeBound = true): string
    {
        $boundAttributes = $this->getBoundAttributes();

        return (new Collection($attributes))
            ->map(function (string $value, string $attribute) use ($escapeBound, $boundAttributes) {
                return $escapeBound && isset($boundAttributes[$attribute]) && $value !== 'true' && ! is_numeric($value)
                    ? "'{$attribute}' => \\Hypervel\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute({$value})"
                    : "'{$attribute}' => {$value}";
            })
            ->implode(',');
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
