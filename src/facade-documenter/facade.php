<?php

declare(strict_types=1);

// Third-party installs invoke via vendor/bin/facade.php; Composer's bin proxy
// sets $_composer_autoload_path. The monorepo fallback handles direct invocation
// from the components repo (src/facade-documenter/facade.php), where no bin proxy
// is involved because the package is satisfied via Composer's "replace" mechanism.
$autoloadPath = $_composer_autoload_path ?? __DIR__ . '/../../vendor/autoload.php';

if (! is_file($autoloadPath)) {
    fwrite(STDERR, "Could not locate Composer autoloader.\n");
    exit(1);
}

require_once $autoloadPath;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprArrayItemNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprArrayNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Node;
use PHPStan\PhpDocParser\Ast\PhpDoc\MethodTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\MethodTagValueParameterNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\MixinTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ThisTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use PHPStan\PhpDocParser\Printer\Printer;

const STRING_REFINEMENT_TYPES = [
    'non-empty-string',
    'non-falsy-string',
    'truthy-string',
    'literal-string',
    'lowercase-string',
    'numeric-string',
    'uppercase-string',
    'callable-string',
    'interface-string',
    'enum-string',
    'trait-string',
];

const INTEGER_REFINEMENT_TYPES = [
    'positive-int',
    'negative-int',
    'non-positive-int',
    'non-negative-int',
    'non-zero-int',
];

const ARRAY_REFINEMENT_TYPES = [
    'list',
    'non-empty-list',
    'non-empty-array',
];

$arguments = $GLOBALS['argv'];
$supportedOptions = ['--lint', '--verbose'];
$unknownOption = collect($arguments)
    ->skip(1)
    ->first(fn ($argument) => str_starts_with($argument, '-') && ! in_array($argument, $supportedOptions, true));

if ($unknownOption !== null) {
    fwrite(STDERR, "Unknown option [{$unknownOption}]. Supported options are --lint and --verbose.\n");
    exit(1);
}

$linting = in_array('--lint', $arguments, true);
$verbose = in_array('--verbose', $arguments, true);
$lintFailed = false;

set_exception_handler('exceptionHandler');

$filesystem = new Filesystem;

collect($arguments)
    ->skip(1)
    ->filter(fn ($arg) => ! str_starts_with($arg, '-'))
    ->map(fn ($class) => new ReflectionClass($class))
    ->each(function ($facade) use ($filesystem, $linting, &$lintFailed) {
        $facadeName = $facade->getName();

        debug("Processing [{$facadeName}]...");

        $proxies = resolveProxies($facade);

        if ($proxies->isEmpty()) {
            echo "Skipping [{$facadeName}] as no proxies were found." . PHP_EOL;

            return;
        }

        // Build a list of methods that are available on the Facade...

        $ignoredMethods = resolveIgnoredMethods($facade);

        $resolvedMethods = $proxies
            ->each(fn ($fqcn) => debug("  - {$fqcn}"))
            // @phpstan-ignore argument.type (reflection checks each name read from a docblock)
            ->map(fn ($fqcn) => new ReflectionClass($fqcn))
            ->flatMap(fn ($class) => [$class, ...resolveDocMixins($class)])
            ->flatMap(resolveMethods(...))
            ->reject(isMagic(...))
            ->reject(isInternal(...))
            ->reject(isDeprecated(...))
            ->reject(fulfillsBuiltinInterface(...))
            ->reject(fn ($method) => conflictsWithFacade($facade, $method))
            ->reject(fn ($method) => $ignoredMethods->containsStrict(strtolower(resolveName($method))))
            // PHP method names are case-insensitive, so collapse different
            // casings of the same method (e.g. Redis "hScan" vs "hscan")
            // down to one entry in the generated @method list.
            ->uniqueStrict(fn ($method) => strtolower(resolveName($method)))
            ->map(normaliseDetails(...));

        // Prepare the @method docblocks...

        $globalClassImports = resolveClassImports($facade)
            ->filter(fn ($fqcn) => ! str_contains(ltrim($fqcn, '\\'), '\\'));

        $methods = $resolvedMethods->map(function ($method) use ($facadeName, $globalClassImports) {
            if ($method instanceof MethodTagValueNode) {
                // The node renders its own static marker, while every facade method must be static.
                $method = ' * @method ' . ($method->isStatic ? '' : 'static ') . (new Printer)->print($method);
            } else {
                $parameters = $method['parameters']->map(function ($parameter) use ($facadeName, $method) {
                    $rest = $parameter['variadic'] ? '...' : '';

                    $default = $parameter['optional']
                        ? ' = ' . resolveDefaultValue(
                            $parameter,
                            $facadeName,
                            $method['declaringClass'],
                            $method['name'],
                        )
                        : '';

                    return "{$parameter['type']} {$rest}{$parameter['name']}{$default}";
                });

                $method = " * @method static {$method['returns']} {$method['name']}{$method['templates']}({$parameters->join(', ')})";
            }

            return shortenImportedGlobalTypes($method, $globalClassImports);
        });

        // Fix: ensure we keep the references to the Carbon library on the Date Facade...

        if ($facadeName === Hypervel\Support\Facades\Date::class) {
            $methods->prepend(' *')
                ->prepend(' * @see https://github.com/briannesbitt/Carbon/blob/master/src/Carbon/Factory.php')
                ->prepend(' * @see https://carbon.nesbot.com/docs/');
        }

        // To support generics, we want to preserve any mixins on the class...

        $currentDocblock = $facade->getDocComment() ?: '';
        $directMixins = resolveDocTags($currentDocblock, '@mixin ');

        if ($methods->isEmpty()) {
            echo "Skipping [{$facadeName}] as no methods were found." . PHP_EOL;

            return;
        }

        // Generate the docblock...

        $docblock = <<< PHP
        /**
        {$methods->join(PHP_EOL)}
         *
        {$proxies->map(fn ($class) => ' * @see ' . Str::start($class, '\\'))->merge($proxies->isNotEmpty() && $directMixins->isNotEmpty() ? [' *'] : [])->merge($directMixins->map(fn ($class) => " * @mixin {$class}"))->join(PHP_EOL)}
         */
        PHP;

        if ($currentDocblock === $docblock) {
            return;
        }

        if ($linting) {
            echo "Did not find expected docblock for [{$facadeName}]." . PHP_EOL . PHP_EOL . $docblock . PHP_EOL . PHP_EOL;
            $lintFailed = true;

            return;
        }

        // Update the facade docblock...

        echo "Updating docblock for [{$facadeName}]." . PHP_EOL;
        /** @var string $path */
        $path = $facade->getFileName();
        $contents = $filesystem->get($path);
        $permissions = $filesystem->chmod($path);

        if ($permissions === false) {
            throw new RuntimeException("Unable to determine the permissions for [{$path}].");
        }

        $filesystem->replace(
            $path,
            str_replace($currentDocblock, $docblock, $contents),
            intval($permissions, 8),
        );
    });

if ($lintFailed) {
    exit(1);
}

echo 'Done.';
exit(0);

/**
 * Handle the uncaught exceptions.
 */
function exceptionHandler(Throwable $exception): never
{
    fwrite(STDERR, (string) $exception . PHP_EOL);
    exit(1);
}

/**
 * Log the given message when running with --verbose.
 */
function debug(string $message): void
{
    global $verbose;

    if ($verbose) {
        echo $message . PHP_EOL;
    }
}

/**
 * Resolve the proxies for the Facade.
 *
 * @param ReflectionClass<object> $class
 * @return Collection<int, string>
 */
function resolveProxies($class)
{
    return resolveDocSees($class)
        ->map(fn ($proxy) => determineFqcn($proxy, $class));
}

/**
 * Determine the fully qualified class name.
 *
 * @param string $class
 * @param ReflectionClass<object> $source
 * @return string
 */
function determineFqcn($class, $source)
{
    $class = (string) $class;

    if (str_starts_with($class, '\\')) {
        $fqcn = ltrim($class, '\\');

        return resolveCanonicalClassName($fqcn) ?? $fqcn;
    }

    if (str_starts_with(strtolower($class), 'namespace\\')) {
        $fqcn = $source->getNamespaceName() . '\\' . substr($class, 10);

        return resolveCanonicalClassName($fqcn) ?? $fqcn;
    }

    $segments = explode('\\', $class, 2);
    $firstSegment = $segments[0];
    $remainder = $segments[1] ?? null;

    foreach (resolveClassImports($source) as $alias => $importedFqcn) {
        if (strcasecmp($alias, $firstSegment) !== 0) {
            continue;
        }

        $fqcn = ltrim($importedFqcn, '\\') . ($remainder === null ? '' : '\\' . $remainder);

        return resolveCanonicalClassName($fqcn) ?? $fqcn;
    }

    $fqcn = ltrim($source->getNamespaceName() . '\\' . $class, '\\');

    return resolveCanonicalClassName($fqcn) ?? $fqcn;
}

/**
 * Resolve the canonical name of an existing class.
 *
 * @return null|class-string
 */
function resolveCanonicalClassName(string $name): ?string
{
    if (! class_exists($name) && ! interface_exists($name)) {
        return null;
    }

    return (new ReflectionClass($name))->getName();
}

/**
 * Resolve a class name relative to the method that declares it.
 *
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @return null|class-string
 */
function resolveRelativeClassName($method, string $name): ?string
{
    // Bounds keep their declaration's imports, but relative types follow the consuming method.
    if ($method instanceof ReflectionClassDocblockContext && $method->method !== null) {
        $method = $method->method;
    }

    return match (strtolower(ltrim($name, '\\'))) {
        'self' => $method->getDeclaringClass()->getName(),
        'static' => $method->sourceClass()->getName(),
        'parent' => ($parent = $method->getDeclaringClass()->getParentClass()) === false
            ? null
            : $parent->getName(),
        default => null,
    };
}

/**
 * Resolve the classes referenced in the @see docblocks.
 *
 * @param ReflectionClass<object> $class
 * @return Collection<int, string>
 */
function resolveDocSees($class)
{
    return resolveDocTags($class->getDocComment() ?: '', '@see ')
        ->reject(fn ($tag) => str_starts_with($tag, 'https://'));
}

/**
 * Resolve the classes referenced methods in the @methods docblocks.
 *
 * @param ReflectionClass<object> $class
 * @return Collection<int, MethodTagValueNode>
 */
function resolveDocMethods($class)
{
    $context = new ReflectionClassDocblockContext($class);

    return collect(parseDocblock($class->getDocComment())->getTags())
        ->filter(fn ($tag) => $tag->value instanceof MethodTagValueNode)
        ->map(function ($tag) use ($context) {
            /** @var MethodTagValueNode $method */
            $method = $tag->value;
            if ($method->templateTypes !== []) {
                $qualified = qualifyFacadeDocNode($context, $method, array_column($method->templateTypes, null, 'name'));
                if ($qualified instanceof MethodTagValueNode) {
                    return $qualified;
                }
            }

            return new MethodTagValueNode(
                $method->isStatic,
                $method->returnType
                    ? new IdentifierTypeNode(resolveDocblockTypes($context, $method->returnType) ?? 'mixed')
                    : new IdentifierTypeNode('void'),
                $method->methodName,
                collect($method->parameters)->map(fn ($parameter) => new MethodTagValueParameterNode(
                    new IdentifierTypeNode(
                        $parameter->type ? (resolveDocblockTypes($context, $parameter->type) ?? 'mixed') : 'mixed'
                    ),
                    $parameter->isReference,
                    $parameter->isVariadic,
                    $parameter->parameterName,
                    $parameter->defaultValue,
                ))->toArray(),
                $method->description,
                [],
            );
        });
}

/**
 * Resolve the parameters type from the @param docblocks.
 *
 * @param ReflectionMethodDecorator $method
 * @param DynamicParameter|ReflectionParameter $parameter
 * @param array<string, TemplateTagValueNode> $templates
 * @return null|string
 */
function resolveDocParamType($method, $parameter, array &$templates)
{
    $docblock = parseDocblock($method->getDocComment());

    $paramTypeNode = collect([
        ...$docblock->getParamTagValues('@phpstan-param'),
        ...$docblock->getParamTagValues(),
    ])
        ->firstWhere('parameterName', '$' . $parameter->getName());

    // As we didn't find a param type, we will now recursively check if the inherited declarations have a value specified...

    if ($paramTypeNode === null) {
        $methodParamType = resolveType($method, $parameter->getType());

        foreach (resolveInheritedMethods($method) as $inherited) {
            if ($parameter instanceof ReflectionParameter) {
                $inheritedParameter = $inherited->getParameters()[$parameter->getPosition()] ?? null;
                $inheritedParamType = $inheritedParameter !== null
                    ? resolveType($inherited, $inheritedParameter->getType())
                    : null;

                // Do not inherit a narrower @param when the override widened its native parameter type.
                if ($methodParamType !== null && $inheritedParamType !== null && $methodParamType !== $inheritedParamType) {
                    continue;
                }
            }

            $resolved = resolveDocParamType($inherited, $parameter, $templates);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    return resolveFacadeSignatureType($method, $paramTypeNode->type, $templates);
}

/**
 * Resolve the return type from the @return docblock.
 *
 * @param ReflectionMethodDecorator $method
 * @param array<string, TemplateTagValueNode> $templates
 * @return null|string
 */
function resolveReturnDocType($method, array &$templates)
{
    $docblock = parseDocblock($method->getDocComment());

    $returnTypeNode = array_values($docblock->getReturnTagValues('@phpstan-return'))[0]
        ?? array_values($docblock->getReturnTagValues())[0]
        ?? null;

    if ($returnTypeNode === null) {
        // Walk inherited declarations just like resolveDocParamType() so implementations
        // that omit redundant @return tags still inherit contract return types.
        $methodNativeType = resolveType($method, $method->getReturnType());

        foreach (resolveInheritedMethods($method) as $inherited) {
            $inheritedNativeType = resolveType($inherited, $inherited->getReturnType());

            // Do not inherit a broader @return when the override narrowed its native return type.
            if ($methodNativeType !== null && ($inheritedNativeType ?? 'mixed') !== $methodNativeType) {
                continue;
            }

            $resolved = resolveReturnDocType($inherited, $templates);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    return resolveFacadeSignatureType($method, $returnTypeNode->type, $templates, isReturn: true);
}

/**
 * Resolve direct inherited method declarations, preferring the parent class over interface prototypes.
 *
 * PHP's ReflectionMethod::getPrototype() jumps straight to the interface and skips
 * intermediate parent classes, so we check the parent class first and keep the
 * prototype as a fallback when a subclass implements an interface its parent does not.
 *
 * @return list<ReflectionMethodDecorator>
 */
function resolveInheritedMethods(ReflectionMethodDecorator $method): array
{
    $inherited = [];
    $declaringClass = $method->getDeclaringClass();
    $parent = $declaringClass->getParentClass();
    $parentDeclaringClass = null;

    if ($parent !== false && $parent->hasMethod($method->getName())) {
        $parentMethod = $parent->getMethod($method->getName());

        if (! $parentMethod->isPrivate()) {
            $parentDeclaringClass = $parentMethod->getDeclaringClass()->getName();
            $inherited[] = new ReflectionMethodDecorator($parentMethod, $method->sourceClass());
        }
    }

    try {
        $prototype = $method->getPrototype();
    } catch (ReflectionException) {
        return $inherited;
    }

    if ($prototype->getDeclaringClass()->getName() !== $parentDeclaringClass) {
        $inherited[] = new ReflectionMethodDecorator($prototype, $method->sourceClass());
    }

    return $inherited;
}

/**
 * Parse the given docblock.
 *
 * @param false|string $docblock
 * @return PhpDocNode
 */
function parseDocblock($docblock)
{
    static $lexer;
    static $parsedDocblocks = [];
    static $phpDocParser;

    $input = $docblock ?: '/** */';

    if (array_key_exists($input, $parsedDocblocks)) {
        return $parsedDocblocks[$input];
    }

    if (! isset($phpDocParser)) {
        $parserConfig = new ParserConfig([]);
        $constExprParser = new ConstExprParser($parserConfig);
        $phpDocParser = new PhpDocParser(
            $parserConfig,
            new TypeParser($parserConfig, $constExprParser),
            $constExprParser,
        );
        $lexer = new Lexer($parserConfig);
    }

    return $parsedDocblocks[$input] = $phpDocParser->parse(
        new TokenIterator($lexer->tokenize($input))
    );
}

/**
 * Keep method templates in a signature when a parameter binds them at the call site.
 *
 * @param array<string, TemplateTagValueNode> $templates
 */
function resolveFacadeSignatureType(ReflectionMethodDecorator $method, TypeNode $type, array &$templates, bool $isReturn = false): ?string
{
    $doc = parseDocblock($method->getDocComment());
    $declared = facadeTemplateTags($doc);

    if ($declared === []) {
        return resolveDocblockTypes($method, $type, isParameter: ! $isReturn);
    }

    $activeTemplates = $isReturn
        ? array_intersect_key($templates, $declared)
        : facadeParamTemplateReferences($doc, $declared);

    if ($activeTemplates === []) {
        return resolveDocblockTypes($method, $type, isParameter: ! $isReturn);
    }

    $node = qualifyFacadeDocNode($method, $type, $activeTemplates);
    if ($node === null) {
        return resolveDocblockTypes($method, $type, isParameter: ! $isReturn);
    }

    if (! $isReturn) {
        $declarations = [];
        $pending = facadeTemplateReferences($node, $activeTemplates);
        while ($pending !== []) {
            $name = array_key_first($pending);
            unset($pending[$name]);
            $qualified = qualifyFacadeDocNode($method, $declared[$name], $declared);
            if (! $qualified instanceof TemplateTagValueNode) {
                return resolveDocblockTypes($method, $type, isParameter: true);
            }
            $qualified->description = '';
            $declarations[$name] = $qualified;
            $pending += array_diff_key(facadeTemplateReferences($qualified, $declared), $declarations);
        }

        // Preserve declaration order, including templates referenced by another template's bound.
        $templates += $declarations;
        $templates = array_replace(array_intersect_key($declared, $templates), $templates);
    }

    $printed = (new Printer)->print($node);

    return $node instanceof CallableTypeNode ? "({$printed})" : $printed;
}

/**
 * Get template tags by name, preferring PHPStan-specific declarations.
 *
 * @return array<string, TemplateTagValueNode>
 */
function facadeTemplateTags(PhpDocNode $doc): array
{
    $templates = [];
    foreach ($doc->getTags() as $tag) {
        if ($tag->value instanceof TemplateTagValueNode
            && (str_starts_with($tag->name, '@phpstan-') || ! isset($templates[$tag->value->name]))) {
            $templates[$tag->value->name] = $tag->value;
        }
    }

    return $templates;
}

/**
 * Find the declared method templates referenced by effective parameter tags.
 *
 * @param array<string, TemplateTagValueNode> $templates
 * @return array<string, TemplateTagValueNode>
 */
function facadeParamTemplateReferences(PhpDocNode $doc, array $templates): array
{
    $params = [];
    foreach ($doc->getParamTagValues('@phpstan-param') as $tag) {
        $params[$tag->parameterName] = $tag->type;
    }
    foreach ($doc->getParamTagValues() as $tag) {
        $params[$tag->parameterName] ??= $tag->type;
    }

    $used = [];
    foreach ($params as $paramType) {
        $used += facadeTemplateReferences($paramType, $templates);
    }

    return $used;
}

/**
 * Find the method templates referenced in this type node.
 *
 * @param array<string, TemplateTagValueNode> $templates
 * @return array<string, TemplateTagValueNode>
 */
function facadeTemplateReferences(Node $node, array $templates): array
{
    if ($node instanceof IdentifierTypeNode) {
        return isset($templates[$node->name]) ? [$node->name => $templates[$node->name]] : [];
    }

    if ($node instanceof CallableTypeNode) {
        $templates = array_diff_key($templates, array_column($node->templateTypes, null, 'name'));
    }

    $used = [];
    foreach (get_object_vars($node) as $name => $property) {
        if ($name === 'keyName' && $property instanceof IdentifierTypeNode) {
            continue;
        }

        foreach (is_array($property) ? $property : [$property] as $child) {
            if ($child instanceof Node) {
                $used += facadeTemplateReferences($child, $templates);
            }
        }
    }

    return $used;
}

/**
 * Copy a PHPDoc type into the facade namespace without widening its inputs.
 *
 * @param array<string, TemplateTagValueNode> $templates
 */
function qualifyFacadeDocNode(ReflectionClassDocblockContext|ReflectionMethodDecorator $method, Node $node, array $templates): ?Node
{
    if ($node instanceof ThisTypeNode) {
        return new IdentifierTypeNode('\\' . $method->sourceClass()->getName());
    }

    if ($node instanceof IdentifierTypeNode) {
        $name = $node->name;
        if (isset($templates[$name]) || isBuiltIn($name) || isStringRefinementType($name)
            || isIntegerRefinementType($name) || isArrayRefinementType($name)
            || in_array($name, ['class-string', 'key-of', 'value-of', 'int-mask', 'int-mask-of', 'min', 'max'], true)) {
            return $node;
        }

        if (resolveTemplateType($method, $name, 1) !== null) {
            return null;
        }

        $resolved = resolveDocblockTypes($method, $node);
        return $resolved === null || $resolved === 'mixed' ? null : new IdentifierTypeNode($resolved);
    }

    if ($node instanceof CallableTypeNode && $node->templateTypes !== []) {
        $templates = array_column($node->templateTypes, null, 'name') + $templates;
    }

    $copy = clone $node;
    if ($copy instanceof ConstFetchNode && $copy->className !== '') {
        $className = resolveClassConstantClass($copy->className, $method);
        if ($className === null) {
            return null;
        }
        $copy->className = '\\' . $className;
    }

    foreach (get_object_vars($copy) as $name => $property) {
        // An unquoted shape key is a literal field name, even if a class has the same name.
        if ($name === 'keyName' && $property instanceof IdentifierTypeNode) {
            continue;
        }

        if ($property instanceof Node) {
            $qualified = qualifyFacadeDocNode($method, $property, $templates);
            if ($qualified === null) {
                return null;
            }
            $copy->{$name} = $qualified;
        } elseif (is_array($property)) {
            foreach ($property as $index => $child) {
                if ($child instanceof Node) {
                    $qualified = qualifyFacadeDocNode($method, $child, $templates);
                    if ($qualified === null) {
                        return null;
                    }
                    $copy->{$name}[$index] = $qualified;
                }
            }
        }
    }

    return $copy;
}

/**
 * Resolve the types from the docblock.
 *
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @param TypeNode $typeNode
 * @param positive-int $depth
 * @return ($depth is 1 ? null|string : string)
 */
function resolveDocblockTypes($method, $typeNode, int $depth = 1, bool $isParameter = false)
{
    try {
        if ($typeNode instanceof UnionTypeNode) {
            return implode('|', resolveDocblockUnionMembers($method, $typeNode, $depth, $isParameter));
        }

        if ($typeNode instanceof IntersectionTypeNode) {
            return collect($typeNode->types)
                ->map(function ($node) use ($method, $depth, $isParameter) {
                    $type = (string) resolveDocblockTypes($method, $node, $depth + 1, $isParameter);

                    return count(splitTopLevelTypes($type)) > 1
                        ? "({$type})"
                        : $type;
                })
                ->uniqueStrict()
                ->implode('&');
        }

        if ($typeNode instanceof GenericTypeNode) {
            // Pseudo-generic wrappers collapse to a plain scalar regardless of
            // their inner type arguments (e.g. class-string<Foo> is still just
            // a string at runtime). Preserving the generic args would emit
            // nonsense like "string<Foo>" or "int<Foo::HEADER_*>" in the final
            // docblock. Real generic classes (e.g. Collection<Foo>) fall
            // through to the default branch which preserves <...>.
            $identifier = (string) $typeNode->type;

            if ($identifier === 'class-string' || isStringRefinementType($identifier)) {
                return 'string';
            }

            // 'int' here covers int<min, max> bounded-int generics;
            // int-mask and int-mask-of land here in wrapped form too.
            if (isIntegerRefinementType($identifier)
                || in_array($identifier, ['int-mask', 'int-mask-of', 'int'], strict: true)) {
                return 'int';
            }

            if (in_array($identifier, ['key-of', 'value-of'], strict: true)) {
                $inner = $typeNode->genericTypes[0] ?? null;

                if ($inner instanceof ConstTypeNode && $inner->constExpr instanceof ConstFetchNode) {
                    return resolveKeyOrValueOf($inner->constExpr, $method, $identifier === 'key-of');
                }

                return 'mixed';
            }

            if (isArrayRefinementType($identifier)) {
                $genericTypes = collect($typeNode->genericTypes)
                    ->map(fn ($node) => resolveDocblockTypes($method, $node, $depth + 1, $isParameter));

                if (in_array($identifier, ['list', 'non-empty-list'], true)) {
                    return 'array<int, ' . ($genericTypes->first() ?? 'mixed') . '>';
                }

                return $genericTypes->isEmpty()
                    ? 'array'
                    : 'array<' . $genericTypes->implode(', ') . '>';
            }

            $baseType = resolveDocblockTypes($method, $typeNode->type, $depth + 1, $isParameter);

            if ($baseType === 'mixed') {
                return 'mixed';
            }

            $genericArgs = collect($typeNode->genericTypes)
                ->map(function (TypeNode $node, int $index) use ($method, $typeNode, $depth, $isParameter): string {
                    $variance = $typeNode->variances[$index] ?? GenericTypeNode::VARIANCE_INVARIANT;

                    // Match GenericTypeNode's rendering: '*' is stored as mixed with
                    // bivariant metadata, but rendering it as mixed changes the type.
                    if ($variance === GenericTypeNode::VARIANCE_BIVARIANT) {
                        return '*';
                    }

                    $type = resolveDocblockTypes($method, $node, $depth + 1, $isParameter);

                    return $variance === GenericTypeNode::VARIANCE_INVARIANT
                        ? $type
                        : $variance . ' ' . $type;
                })
                ->filter();

            // Use all() === [] instead of isEmpty(); Hypervel's Collection::isEmpty()
            // has a PHPDoc-narrowed signature that phpstan incorrectly flags as
            // always-false after filter().
            if ($genericArgs->all() === []) {
                return $baseType;
            }

            return $baseType . '<' . $genericArgs->implode(', ') . '>';
        }

        if ($typeNode instanceof ThisTypeNode) {
            return '\\' . $method->sourceClass()->getName();
        }

        if ($typeNode instanceof ArrayTypeNode) {
            $type = (string) resolveDocblockTypes($method, $typeNode->type, $depth + 1, $isParameter);

            return count(splitTopLevelTypes($type)) > 1
                || count(splitTopLevelTypes($type, '&')) > 1
                    ? "({$type})[]"
                    : "{$type}[]";
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            if (($templateType = resolveTemplateType($method, $typeNode->name, $depth + 1)) !== null) {
                return $templateType;
            }

            if (($relative = resolveRelativeClassName($method, $typeNode->name)) !== null) {
                return '\\' . $relative;
            }

            if (isBuiltIn($typeNode->name)) {
                return (string) $typeNode;
            }

            if (isStringRefinementType($typeNode->name)) {
                return $isParameter ? $typeNode->name : 'string';
            }

            if (isIntegerRefinementType($typeNode->name)) {
                return $isParameter ? $typeNode->name : 'int';
            }

            if ($typeNode->name === 'class-string') {
                return 'string';
            }

            if (isArrayRefinementType($typeNode->name)) {
                return 'array';
            }

            if (in_array($typeNode->name, ['int-mask', 'int-mask-of'], strict: true)) {
                return 'int';
            }

            $determinedFqcn = determineFqcn($typeNode->name, resolveImportSource($method));

            foreach ([$determinedFqcn, $typeNode->name] as $name) {
                if (($canonical = resolveCanonicalClassName($name)) !== null) {
                    return Str::start($canonical, '\\');
                }

                if (isKnownOptionalDependency($name)) {
                    return (string) $name;
                }
            }

            return 'mixed';
        }

        if ($typeNode instanceof ConditionalTypeNode) {
            $if = resolveDocblockTypes($method, $typeNode->if, $depth + 1, $isParameter);
            $else = resolveDocblockTypes($method, $typeNode->else, $depth + 1, $isParameter);

            return flattenConditionalBranches($if, $else);
        }

        if ($typeNode instanceof NullableTypeNode) {
            return implode('|', resolveDocblockUnionMembers($method, $typeNode, $depth, $isParameter));
        }

        if ($typeNode instanceof CallableTypeNode) {
            $node = qualifyFacadeDocNode($method, $typeNode, []);
            return $node === null
                ? resolveDocblockTypes($method, $typeNode->identifier, $depth + 1, $isParameter)
                : '(' . (new Printer)->print($node) . ')';
        }

        if ($typeNode instanceof ConstTypeNode) {
            if ($typeNode->constExpr instanceof ConstFetchNode) {
                return resolveConstFetchType($typeNode->constExpr, $method);
            }

            if ($typeNode->constExpr instanceof ConstExprStringNode) {
                return 'string';
            }

            if ($typeNode->constExpr instanceof ConstExprIntegerNode) {
                return 'int';
            }

            if ($typeNode->constExpr instanceof ConstExprNullNode) {
                return 'null';
            }

            if ($typeNode->constExpr instanceof ConstExprFloatNode) {
                return 'float';
            }

            if ($typeNode->constExpr instanceof ConstExprFalseNode) {
                return 'false';
            }

            if ($typeNode->constExpr instanceof ConstExprTrueNode) {
                return 'true';
            }

            $class = $typeNode->constExpr::class;
            throw new UnresolvableType('resolveDocblockTypes', <<<MESSAGE
                Unknown constant type [{$class}] encountered when evaluating [{$method->sourceClass()->getName()}::{$method->getName()}].
                MESSAGE);
        }

        if ($typeNode instanceof ArrayShapeNode) {
            $node = qualifyFacadeDocNode($method, $typeNode, []);

            return $node === null ? 'array' : (new Printer)->print($node);
        }

        if ($typeNode instanceof ConditionalTypeForParameterNode) {
            $if = resolveDocblockTypes($method, $typeNode->if, $depth + 1, $isParameter);
            $else = resolveDocblockTypes($method, $typeNode->else, $depth + 1, $isParameter);

            if ($if === $else) {
                return $if;
            }

            if (! canPreserveConditionalTarget($method, $typeNode->targetType)) {
                return flattenConditionalBranches($if, $else);
            }

            $target = resolveDocblockTypes($method, $typeNode->targetType, $depth + 1, $isParameter);

            return sprintf(
                '(%s %s %s ? %s : %s)',
                $typeNode->parameterName,
                $typeNode->negated ? 'is not' : 'is',
                $target,
                $if,
                $else,
            );
        }

        $class = $typeNode::class;

        throw new UnresolvableType('resolveDocblockTypes', <<<MESSAGE
            Unknown type node [{$class}] encountered when evaluating [{$method->sourceClass()->getName()}::{$method->getName()}].
            MESSAGE);
    } catch (UnresolvableType $e) {
        if ($depth > 1) {
            throw $e;
        }

        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        fwrite(STDERR, 'You can safely ignore this message if there is a native type declaration in place, which will be used as a fallback.' . PHP_EOL);
        fwrite(STDERR, "You may tweak the {$e->method} function of the facade-documenter if a fix is required." . PHP_EOL . PHP_EOL);

        return null;
    }
}

/**
 * Resolve and flatten the members of a PHPDoc union.
 *
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @param TypeNode $typeNode
 * @param positive-int $depth
 * @return list<string>
 */
function resolveDocblockUnionMembers($method, $typeNode, int $depth, bool $isParameter): array
{
    if ($typeNode instanceof UnionTypeNode) {
        $members = [];

        foreach ($typeNode->types as $node) {
            foreach (resolveDocblockUnionMembers($method, $node, $depth + 1, $isParameter) as $member) {
                if (! in_array($member, $members, true)) {
                    $members[] = $member;
                }
            }
        }

        return in_array('mixed', $members, true) ? ['mixed'] : $members;
    }

    if ($typeNode instanceof NullableTypeNode) {
        $members = resolveDocblockUnionMembers($method, $typeNode->type, $depth + 1, $isParameter);

        if (in_array('mixed', $members, true)) {
            return ['mixed'];
        }

        if (! in_array('null', $members, true)) {
            $members[] = 'null';
        }

        return $members;
    }

    $type = (string) resolveDocblockTypes($method, $typeNode, $depth + 1, $isParameter);
    $members = [];

    foreach (splitTopLevelTypes($type) as $member) {
        $members[] = count(splitTopLevelTypes($member, '&')) > 1 ? "({$member})" : $member;
    }

    return $members;
}

/**
 * Resolve a template bound from the method or its declaring class or trait.
 *
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @param positive-int $depth
 */
function resolveTemplateType($method, string $name, int $depth): ?string
{
    static $resolving = [];

    $docblock = parseDocblock($method->getDocComment());
    $template = facadeTemplateTags($docblock)[$name] ?? null;

    if ($template === null) {
        // Trait methods keep the trait's template declarations and imports.
        return $method instanceof ReflectionMethodDecorator
            ? resolveTemplateType(new ReflectionClassDocblockContext(resolveImportSource($method), $method), $name, $depth)
            : null;
    }

    $scope = $method instanceof ReflectionMethodDecorator
        ? $method->getDeclaringClass()->getName() . '::' . $method->getName()
        : $method->getName();
    $key = $scope . ':' . $name;

    if (isset($resolving[$key])) {
        return 'mixed';
    }

    $resolving[$key] = true;

    try {
        return $template->bound === null
            ? 'mixed'
            : resolveDocblockTypes($method, $template->bound, $depth) ?? 'mixed';
    } finally {
        unset($resolving[$key]);
    }
}

/**
 * Determine whether the identifier is a string refinement.
 */
function isStringRefinementType(string $name): bool
{
    return in_array($name, STRING_REFINEMENT_TYPES, true);
}

/**
 * Determine whether the identifier is an integer refinement.
 */
function isIntegerRefinementType(string $name): bool
{
    return in_array($name, INTEGER_REFINEMENT_TYPES, true);
}

/**
 * Determine whether the identifier is an array refinement.
 */
function isArrayRefinementType(string $name): bool
{
    return in_array($name, ARRAY_REFINEMENT_TYPES, true);
}

/**
 * Resolve the inferred PHP type of a class-constant fetch such as Foo::BAR
 * or a wildcard like Foo::PREFIX_*.
 *
 * Handles single constants via Reflection and wildcard patterns by iterating
 * matching constants and unioning their inferred value types. Returns 'mixed'
 * when the constant or class cannot be resolved.
 *
 * @param ConstFetchNode $node
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @return string
 */
function resolveConstFetchType($node, $method)
{
    $className = resolveClassConstantClass($node->className, $method);

    if ($className === null) {
        return 'mixed';
    }

    $reflection = new ReflectionClass($className);

    if (str_contains($node->name, '*')) {
        $prefix = rtrim($node->name, '*');

        $types = collect($reflection->getReflectionConstants())
            ->filter(fn ($constant) => str_starts_with($constant->getName(), $prefix))
            ->map(fn ($constant) => inferValueType($constant->getValue()))
            ->uniqueStrict()
            ->values();

        return $types->isEmpty() ? 'mixed' : $types->implode('|');
    }

    if (! $reflection->hasConstant($node->name)) {
        return 'mixed';
    }

    return inferValueType($reflection->getConstant($node->name));
}

/**
 * Resolve key-of<...> / value-of<...> when the inner type is a ConstFetchNode.
 *
 * @param ConstFetchNode $node
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @param bool $keyType true to resolve the key type, false to resolve the value type
 * @return string
 */
function resolveKeyOrValueOf($node, $method, $keyType)
{
    $className = resolveClassConstantClass($node->className, $method);

    if ($className === null) {
        return 'mixed';
    }

    $reflection = new ReflectionClass($className);

    if (! $reflection->hasConstant($node->name)) {
        return 'mixed';
    }

    $value = $reflection->getConstant($node->name);

    if (! is_array($value) || $value === []) {
        return 'mixed';
    }

    $types = collect($keyType ? array_keys($value) : array_values($value))
        ->map(fn ($element) => inferValueType($element))
        ->uniqueStrict()
        ->values();

    return $types->implode('|');
}

/**
 * Resolve the target class for a ConstFetchNode's className reference.
 *
 * Handles "self" / "static" / "parent" aliases and resolves unqualified class
 * references against the method's use-statement imports and namespace. Returns
 * null when the class cannot be found.
 *
 * @param string $className
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @return null|class-string
 */
function resolveClassConstantClass($className, $method)
{
    $trimmed = ltrim($className, '\\');

    if (($relative = resolveRelativeClassName($method, $trimmed)) !== null) {
        return $relative;
    }

    $determined = ltrim(determineFqcn($className, resolveImportSource($method)), '\\');

    return resolveCanonicalClassName($determined)
        ?? resolveCanonicalClassName($trimmed);
}

/**
 * Infer a PHPDoc-friendly type string from a concrete PHP value.
 *
 * @param mixed $value
 * @return string
 */
function inferValueType($value)
{
    return match (true) {
        is_int($value) => 'int',
        is_float($value) => 'float',
        is_string($value) => 'string',
        is_bool($value) => 'bool',
        is_array($value) => 'array',
        is_object($value) => '\\' . get_class($value),
        is_null($value) => 'null',
        default => 'mixed',
    };
}

/**
 * Determine whether a conditional target can be preserved without broadening.
 *
 * Unknown node types must return false so new PHPDoc syntax falls back to a
 * conservative union instead of producing a misleading conditional.
 *
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @param TypeNode $typeNode
 * @return bool
 */
function canPreserveConditionalTarget($method, $typeNode)
{
    if ($typeNode instanceof ThisTypeNode) {
        return true;
    }

    if ($typeNode instanceof UnionTypeNode || $typeNode instanceof IntersectionTypeNode) {
        return collect($typeNode->types)
            ->every(fn ($nestedType) => canPreserveConditionalTarget($method, $nestedType));
    }

    if ($typeNode instanceof NullableTypeNode || $typeNode instanceof ArrayTypeNode) {
        return canPreserveConditionalTarget($method, $typeNode->type);
    }

    if ($typeNode instanceof GenericTypeNode) {
        $identifier = (string) $typeNode->type;

        if (isStringRefinementType($identifier)
            || isIntegerRefinementType($identifier)
            || isArrayRefinementType($identifier)
            || in_array($identifier, ['class-string', 'int', 'int-mask', 'int-mask-of', 'key-of', 'value-of'], true)) {
            return false;
        }

        return canPreserveConditionalTarget($method, $typeNode->type)
            && collect($typeNode->genericTypes)
                ->every(fn ($nestedType) => canPreserveConditionalTarget($method, $nestedType));
    }

    if ($typeNode instanceof IdentifierTypeNode) {
        if (resolveTemplateType($method, $typeNode->name, 1) !== null) {
            return false;
        }

        if (isStringRefinementType($typeNode->name)
            || isIntegerRefinementType($typeNode->name)
            || isArrayRefinementType($typeNode->name)
            || in_array($typeNode->name, ['class-string', 'int-mask', 'int-mask-of', 'key-of', 'value-of'], true)) {
            return false;
        }

        if (resolveRelativeClassName($method, $typeNode->name) !== null) {
            return true;
        }

        if (isBuiltIn($typeNode->name)) {
            return true;
        }

        $determinedFqcn = determineFqcn($typeNode->name, resolveImportSource($method));

        foreach ([$determinedFqcn, $typeNode->name] as $name) {
            if (resolveCanonicalClassName($name) !== null || isKnownOptionalDependency($name)) {
                return true;
            }
        }

        return false;
    }

    return $typeNode instanceof ConstTypeNode
        && ($typeNode->constExpr instanceof ConstExprNullNode
            || $typeNode->constExpr instanceof ConstExprFalseNode
            || $typeNode->constExpr instanceof ConstExprTrueNode);
}

/**
 * Flatten, collapse, and deduplicate resolved conditional branches.
 */
function flattenConditionalBranches(string $if, string $else): string
{
    $members = collect([
        ...splitTopLevelTypes($if),
        ...splitTopLevelTypes($else),
    ])->uniqueStrict();

    return $members->containsStrict('mixed') ? 'mixed' : $members->implode('|');
}

/**
 * Split a type string on a top-level separator while preserving separators
 * inside angle brackets or parentheses.
 *
 * @return array<int, string>
 */
function splitTopLevelTypes(string $type, string $separator = '|'): array
{
    if (! str_contains($type, $separator)) {
        return $type === '' ? [] : [$type];
    }

    static $lexer = new Lexer(new ParserConfig([]));
    $parts = [];
    $buffer = '';
    $depth = 0;

    foreach ($lexer->tokenize($type) as [$token]) {
        if (in_array($token, ['<', '(', '{', '['], true)) {
            ++$depth;
        } elseif (in_array($token, ['>', ')', '}', ']'], true)) {
            --$depth;
        }

        if ($token === $separator && $depth === 0) {
            $parts[] = $buffer;
            $buffer = '';

            continue;
        }

        $buffer .= $token;
    }

    $parts[] = $buffer;

    return array_values(array_filter($parts, fn ($part) => $part !== ''));
}

/**
 * Merge the docblock-resolved type string with the native reflection type,
 * preserving the docblock's precision while honoring native nullability.
 *
 * Prefers the docblock type (richer — may include generics, class-string, etc.)
 * but unions it with "null" when the native signature is nullable and the
 * docblock didn't already express nullability. Skips the null-append when the
 * resolved type is "mixed" (which already subsumes null) to avoid redundant
 * "mixed|null" output.
 *
 * @param array<string, TemplateTagValueNode> $templates
 */
function mergeDocblockTypeWithNativeNullability(?string $docblockType, ?string $nativeType, array $templates): ?string
{
    $resolved = $docblockType ?? $nativeType;

    if ($resolved === null) {
        return null;
    }

    if ($nativeType === null) {
        return $resolved;
    }

    $nativeMembers = splitTopLevelTypes($nativeType);
    $resolvedMembers = splitTopLevelTypes($resolved);

    $nativeIsNullable = in_array('null', $nativeMembers, true);
    $allowsNull = array_any($resolvedMembers, static fn (string $member): bool => facadeTypeAllowsNull($member, $templates));
    $resolvedIsConditional = count($resolvedMembers) === 1
        && str_starts_with($resolved, '($')
        && str_ends_with($resolved, ')');

    // Preserved parameter conditionals own nullability within their branches.
    if ($nativeIsNullable && ! $allowsNull && ! $resolvedIsConditional) {
        $resolvedMembers[] = 'null';
    }

    return collect($resolvedMembers)
        ->filter()
        ->uniqueStrict()
        ->implode('|');
}

/**
 * Check whether a type or its template bound already admits null.
 *
 * @param array<string, TemplateTagValueNode> $templates
 */
function facadeTypeAllowsNull(string $type, array $templates): bool
{
    if (str_starts_with($type, '?') || $type === 'null' || $type === 'mixed') {
        return true;
    }
    if (! isset($templates[$type])) {
        return false;
    }

    // Adding a separate null member would stop PHPStan inferring null through the template.
    $bound = $templates[$type]->bound;
    unset($templates[$type]);

    return $bound === null || array_any(
        $bound instanceof UnionTypeNode ? $bound->types : [$bound],
        static fn (TypeNode $member): bool => $member instanceof NullableTypeNode
            || ($member instanceof IdentifierTypeNode && facadeTypeAllowsNull($member->name, $templates)),
    );
}

/**
 * Determine if the type is a built-in.
 *
 * @param string $type
 * @return bool
 */
function isBuiltIn($type)
{
    return in_array($type, [
        'null', 'bool', 'int', 'float', 'string', 'array', 'object',
        'resource', 'never', 'void', 'mixed', 'iterable', 'true', 'false',
        'callable', 'array-key',
    ], true);
}

/**
 * Determine if the type is known optional dependency.
 *
 * @param string $type
 * @return bool
 */
function isKnownOptionalDependency($type)
{
    return in_array(Str::start($type, '\\'), [
        '\Pusher\Pusher',
    ], true);
}

/**
 * Resolve the declared type.
 *
 * @param ReflectionMethodDecorator $method
 * @param null|ReflectionType $type
 * @return null|string
 */
function resolveType($method, $type)
{
    if ($type instanceof ReflectionIntersectionType) {
        return collect($type->getTypes())
            ->map(fn ($type) => resolveType($method, $type))
            ->filter()
            ->uniqueStrict()
            ->join('&');
    }

    if ($type instanceof ReflectionUnionType) {
        return collect($type->getTypes())
            ->map(function ($type) use ($method) {
                $resolved = resolveType($method, $type);

                return $type instanceof ReflectionIntersectionType
                    ? "({$resolved})"
                    : $resolved;
            })
            ->filter()
            ->uniqueStrict()
            ->join('|');
    }

    if ($type instanceof ReflectionNamedType && $type->getName() === 'null') {
        return 'null';
    }

    if ($type instanceof ReflectionNamedType) {
        $relative = resolveRelativeClassName($method, $type->getName());
        $base = $relative === null
            ? ($type->isBuiltin() ? '' : '\\') . $type->getName()
            : '\\' . $relative;

        if ($type->allowsNull() && $type->getName() !== 'mixed') {
            return $base . '|null';
        }

        return $base;
    }

    return null;
}

/**
 * Resolve the docblock tags.
 *
 * @param false|string $docblock
 * @param string $tag
 * @return Collection<int, string>
 */
function resolveDocTags($docblock, $tag)
{
    return Str::of($docblock)
        ->after('/**')
        ->beforeLast('*/')
        ->explode("\n")
        ->map(fn ($line) => ltrim($line, " \t*"))
        ->filter(fn ($line) => str_starts_with($line, $tag))
        ->map(fn ($line) => Str::of($line)->after($tag)->trim()->toString())
        ->values();
}

/**
 * Resolve method names that should be excluded from a facade docblock.
 *
 * @param ReflectionClass<object> $facade
 * @return Collection<int, string>
 */
function resolveIgnoredMethods($facade)
{
    if (! $facade->hasMethod('ignoredFacadeDocumenterMethods')) {
        return collect();
    }

    $method = $facade->getMethod('ignoredFacadeDocumenterMethods');

    return collect($method->invoke(null))
        ->map(fn ($method) => strtolower((string) $method))
        ->values();
}

/**
 * Recursively resolve docblock mixins.
 *
 * @param ReflectionClass<object> $class
 * @param Collection<int, class-string> $encountered
 * @return Collection<int, ReflectionClass<object>>
 */
function resolveDocMixins($class, $encountered = new Collection)
{
    if ($encountered->containsStrict($class->getName())) {
        return collect();
    }

    debug("Resolving mixins for [{$class->getName()}]...");

    $encountered[] = $class->getName();

    return collect(parseDocblock($class->getDocComment())->getMixinTagValues())
        ->map(fn (MixinTagValueNode $mixin): string => (string) ($mixin->type instanceof GenericTypeNode ? $mixin->type->type : $mixin->type))
        ->map(fn ($mixin) => determineFqcn($mixin, $class))
        ->each(fn ($mixin) => debug("  - {$mixin}"))
        // @phpstan-ignore argument.type (reflection checks each name read from a docblock)
        ->map(fn ($mixin) => new ReflectionClass($mixin))
        ->flatMap(fn ($mixin) => [$mixin, ...resolveDocMixins($mixin, $encountered)]);
}

/**
 * Resolve the classes referenced methods in the @methods docblocks.
 *
 * @param ReflectionMethodDecorator $method
 * @return Collection<int, string>
 */
function resolveDocParameters($method)
{
    return resolveDocTags($method->getDocComment() ?: '', '@param ')
        ->map(fn ($tag) => Str::squish($tag));
}

/**
 * Determine if the method is magic.
 *
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return bool
 */
function isMagic($method)
{
    return Str::startsWith(resolveName($method), '__');
}

/**
 * Determine if the method is marked as @internal.
 *
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return bool
 */
function isInternal($method)
{
    if ($method instanceof MethodTagValueNode) {
        return false;
    }

    return resolveDocTags($method->getDocComment(), '@internal')->isNotEmpty();
}

/**
 * Determine if the method is deprecated.
 *
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return bool
 */
function isDeprecated($method)
{
    if ($method instanceof MethodTagValueNode) {
        return false;
    }

    return $method->isDeprecated() || resolveDocTags($method->getDocComment(), '@deprecated')->isNotEmpty();
}

/**
 * Determine if the method is for a builtin contract.
 *
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return bool
 */
function fulfillsBuiltinInterface($method)
{
    if ($method instanceof MethodTagValueNode) {
        return false;
    }

    if ($method->sourceClass()->implementsInterface(ArrayAccess::class)) {
        return in_array($method->getName(), ['offsetExists', 'offsetGet', 'offsetSet', 'offsetUnset'], true);
    }

    return false;
}

/**
 * Resolve the methods name.
 *
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return string
 */
function resolveName($method)
{
    return $method instanceof MethodTagValueNode
        ? $method->methodName
        : $method->getName();
}

/**
 * Resolve the classes methods.
 *
 * @param ReflectionClass<object> $class
 * @return Collection<int, MethodTagValueNode|ReflectionMethodDecorator>
 */
function resolveMethods($class)
{
    return collect($class->getMethods(ReflectionMethod::IS_PUBLIC))
        ->map(fn ($method) => new ReflectionMethodDecorator($method, $class))
        ->merge(resolveDocMethods($class))
        // PHP 8.5 binds traits before parent classes, making reflection order version-dependent.
        // Stable sorting also keeps native methods ahead of same-name @method tags.
        ->sortBy(fn ($method) => strtolower(resolveName($method)));
}

/**
 * Determine if the given method conflicts with a Facade method.
 *
 * @param ReflectionClass<object> $facade
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return bool
 */
function conflictsWithFacade($facade, $method)
{
    static $facadeMethodNames = [];

    $facadeName = $facade->getName();
    $facadeMethodNames[$facadeName] ??= array_map(
        fn ($method) => strtolower($method->getName()),
        $facade->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC),
    );

    return in_array(strtolower(resolveName($method)), $facadeMethodNames[$facadeName], true);
}

/**
 * Normalise the method details into a easier format to work with.
 *
 * @param MethodTagValueNode|ReflectionMethodDecorator $method
 * @return array{name: string, templates: string, declaringClass: class-string, parameters: Collection<int, array{name: string, optional: bool, default: mixed, variadic: bool, type: string}>, returns: string}|MethodTagValueNode
 */
function normaliseDetails($method)
{
    if ($method instanceof MethodTagValueNode) {
        return $method;
    }

    $templates = [];
    $parameters = resolveParameters($method)->map(function ($parameter) use ($method, &$templates) {
        return [
            'name' => '$' . $parameter->getName(),
            'optional' => $parameter->isOptional() && ! $parameter->isVariadic(),
            'default' => $parameter->isDefaultValueAvailable()
                ? $parameter->getDefaultValue()
                : "❌ Unknown default for [{$parameter->getName()}] in [{$method->getDeclaringClass()->getName()}::{$method->getName()}] ❌",
            'variadic' => $parameter->isVariadic(),
            'type' => mergeDocblockTypeWithNativeNullability(
                resolveDocParamType($method, $parameter, $templates),
                resolveType($method, $parameter->getType()),
                $templates,
            ) ?? 'mixed',
        ];
    });
    $return = mergeDocblockTypeWithNativeNullability(
        resolveReturnDocType($method, $templates),
        resolveType($method, $method->getReturnType()),
        $templates,
    ) ?? 'void';

    return [
        'name' => $method->getName(),
        'templates' => $templates === [] ? '' : '<' . implode(', ', array_map((new Printer)->print(...), $templates)) . '>',
        'declaringClass' => $method->getDeclaringClass()->getName(),
        'parameters' => $parameters,
        'returns' => $return,
    ];
}

/**
 * Resolve the parameters for the method.
 *
 * @param ReflectionMethodDecorator $method
 * @return Collection<int, DynamicParameter|ReflectionParameter>
 */
function resolveParameters($method)
{
    $dynamicParameters = resolveDocParameters($method)
        ->skip($method->getNumberOfParameters())
        ->mapInto(DynamicParameter::class);

    return collect($method->getParameters())->merge($dynamicParameters);
}

/**
 * Resolve the class whose file should be scanned for use imports when resolving
 * types inside a method's docblock. When a method was inherited from a trait,
 * the exact direct or nested trait source range holds the relevant `use`
 * statements.
 *
 * @param ReflectionClassDocblockContext|ReflectionMethodDecorator $method
 * @return ReflectionClass<object>
 */
function resolveImportSource($method)
{
    $declaringClass = $method->getDeclaringClass();
    $filename = $method->getFileName();
    $startLine = $method->getStartLine();

    if ($filename === false || $startLine === false) {
        return $declaringClass;
    }

    foreach (resolveNestedTraits($declaringClass) as $trait) {
        $traitFilename = $trait->getFileName();
        $traitStartLine = $trait->getStartLine();
        $traitEndLine = $trait->getEndLine();

        if ($traitFilename !== false
            && $traitStartLine !== false
            && $traitEndLine !== false
            && $traitFilename === $filename
            && $traitStartLine <= $startLine
            && $startLine <= $traitEndLine) {
            return $trait;
        }
    }

    return $declaringClass;
}

/**
 * Resolve every direct and nested trait used by a class.
 *
 * @param ReflectionClass<object> $class
 * @param array<class-string, true> $resolved
 * @return list<ReflectionClass<object>>
 */
function resolveNestedTraits(ReflectionClass $class, array &$resolved = []): array
{
    $traits = [];

    foreach ($class->getTraits() as $trait) {
        if (isset($resolved[$trait->getName()])) {
            continue;
        }

        $resolved[$trait->getName()] = true;
        $traits[] = $trait;
        $traits = [...$traits, ...resolveNestedTraits($trait, $resolved)];
    }

    return $traits;
}

/**
 * Resolve the classes imports.
 *
 * @param ReflectionClass<object> $class
 * @return Collection<string, string>
 */
function resolveClassImports($class)
{
    static $classImports = [];

    $className = $class->getName();

    if (array_key_exists($className, $classImports)) {
        return collect($classImports[$className]);
    }

    // @phpstan-ignore argument.type (docblock types are only resolved for classes with a source file)
    $source = file_get_contents($class->getFileName());
    // @phpstan-ignore argument.type (an unreadable source file must fail here)
    $prefix = implode("\n", array_slice(explode("\n", $source), 0, $class->getStartLine() - 1));
    /** @var list<PhpToken> $tokens */
    $tokens = PhpToken::tokenize($prefix);
    $imports = [];
    $namespaceName = '';
    $namespaceTopLevelDepth = 0;
    $braceDepth = 0;

    foreach ($tokens as $index => $token) {
        if ($token->id === T_NAMESPACE) {
            $namespaceName = '';
            $imports = [];

            for ($namespaceIndex = $index + 1; isset($tokens[$namespaceIndex]); ++$namespaceIndex) {
                $namespaceToken = $tokens[$namespaceIndex];

                if ($namespaceToken->text === ';') {
                    $namespaceTopLevelDepth = $braceDepth;

                    break;
                }

                if ($namespaceToken->text === '{') {
                    $namespaceTopLevelDepth = $braceDepth + 1;

                    break;
                }

                if (! isIgnorablePhpToken($namespaceToken)) {
                    $namespaceName .= $namespaceToken->text;
                }
            }
        }

        if ($token->id === T_USE) {
            $nextIndex = nextSignificantPhpTokenIndex($tokens, $index + 1);

            if ($nextIndex !== null
                && $tokens[$nextIndex]->text !== '('
                && $braceDepth === $namespaceTopLevelDepth) {
                $statementTokens = [];

                for ($useIndex = $index + 1; isset($tokens[$useIndex]); ++$useIndex) {
                    if ($tokens[$useIndex]->text === ';') {
                        break;
                    }

                    $statementTokens[] = $tokens[$useIndex];
                }

                foreach (parseClassUseStatement($statementTokens) as $alias => $fqcn) {
                    $imports[$alias] = $fqcn;
                }

                continue;
            }
        }

        // Interpolated strings close their special opening token with an ordinary brace.
        if ($token->text === '{'
            || $token->id === T_CURLY_OPEN
            || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
            ++$braceDepth;
        } elseif ($token->text === '}') {
            --$braceDepth;
        }
    }

    $classImports[$className] = $namespaceName === $class->getNamespaceName()
        ? $imports
        : [];

    return collect($classImports[$className]);
}

/**
 * Determine whether a PHP token can be ignored while reading syntax.
 */
function isIgnorablePhpToken(PhpToken $token): bool
{
    return in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
}

/**
 * Return the next significant PHP token index.
 *
 * @param list<PhpToken> $tokens
 */
function nextSignificantPhpTokenIndex(array $tokens, int $offset): ?int
{
    for ($index = $offset; isset($tokens[$index]); ++$index) {
        if (! isIgnorablePhpToken($tokens[$index])) {
            return $index;
        }
    }

    return null;
}

/**
 * Parse the class imports from one namespace-level use statement.
 *
 * @param list<PhpToken> $tokens
 * @return array<string, string>
 */
function parseClassUseStatement(array $tokens): array
{
    $tokens = array_values(array_filter(
        $tokens,
        fn (PhpToken $token) => ! isIgnorablePhpToken($token),
    ));

    if ($tokens === [] || in_array($tokens[0]->id, [T_FUNCTION, T_CONST], true)) {
        return [];
    }

    $groupStart = null;

    foreach ($tokens as $index => $token) {
        if ($token->text === '{') {
            $groupStart = $index;

            break;
        }
    }

    if ($groupStart === null) {
        return parseClassUseSegments(splitClassUseSegments($tokens));
    }

    $prefix = rtrim(implode('', array_map(
        fn (PhpToken $token) => $token->text,
        array_slice($tokens, 0, $groupStart),
    )), '\\');
    $groupEnd = array_key_last($tokens);

    while ($tokens[$groupEnd]->text !== '}') {
        --$groupEnd;
    }

    return parseClassUseSegments(
        splitClassUseSegments(array_slice($tokens, $groupStart + 1, $groupEnd - $groupStart - 1)),
        $prefix,
    );
}

/**
 * Split use-statement tokens into comma-separated imports.
 *
 * @param list<PhpToken> $tokens
 * @return list<list<PhpToken>>
 */
function splitClassUseSegments(array $tokens): array
{
    $segments = [];
    $segment = [];

    foreach ($tokens as $token) {
        if ($token->text === ',') {
            $segments[] = $segment;
            $segment = [];

            continue;
        }

        $segment[] = $token;
    }

    if ($segment !== []) {
        $segments[] = $segment;
    }

    return $segments;
}

/**
 * Convert parsed use segments into an alias map.
 *
 * @param list<list<PhpToken>> $segments
 * @return array<string, string>
 */
function parseClassUseSegments(array $segments, string $prefix = ''): array
{
    $imports = [];

    foreach ($segments as $segment) {
        if ($segment === [] || in_array($segment[0]->id, [T_FUNCTION, T_CONST], true)) {
            continue;
        }

        $aliasIndex = null;

        foreach ($segment as $index => $token) {
            if ($token->id === T_AS) {
                $aliasIndex = $index;

                break;
            }
        }

        $nameTokens = $aliasIndex === null ? $segment : array_slice($segment, 0, $aliasIndex);
        $name = ltrim(implode('', array_map(fn (PhpToken $token) => $token->text, $nameTokens)), '\\');

        if ($name === '') {
            continue;
        }

        $fqcn = ltrim($prefix . ($prefix === '' ? '' : '\\') . $name, '\\');
        $alias = $aliasIndex === null
            ? Str::afterLast($name, '\\')
            : implode('', array_map(
                fn (PhpToken $token) => $token->text,
                array_slice($segment, $aliasIndex + 1),
            ));

        $imports[$alias] = '\\' . $fqcn;
    }

    return $imports;
}

/**
 * Shorten global method types already imported by the facade.
 *
 * PHP-CS-Fixer's global_namespace_import rule manages this exact set, so
 * matching its representation keeps generated metadata stable after formatting.
 *
 * @param string $method
 * @param Collection<string, string> $imports
 * @return string
 */
function shortenImportedGlobalTypes($method, $imports)
{
    return $imports->reduce(
        fn ($method, $fqcn, $alias) => Str::of($method)
            ->replaceMatches('/(?<![A-Za-z0-9_])' . preg_quote($fqcn, '/') . '(?![A-Za-z0-9_\\\])/', $alias)
            ->toString(),
        $method
    );
}

/**
 * Resolve the default value for the parameter.
 *
 * @param array{name: string, optional: bool, default: mixed, variadic: bool, type: string} $parameter
 */
function resolveDefaultValue(array $parameter, string $facade, string $declaringClass, string $method): string
{
    // Reflection limitation fix for:
    // - Hypervel\Filesystem\Filesystem::ensureDirectoryExists()
    // - Hypervel\Filesystem\Filesystem::makeDirectory()
    if ($parameter['name'] === '$mode' && $parameter['default'] === 493) {
        return '0755';
    }

    $context = "parameter [{$parameter['name']}] on [{$declaringClass}::{$method}] while generating [{$facade}]";

    return (string) resolveDefaultValueNode($parameter['default'], $context);
}

/**
 * Resolve a PHP value into a PHPDoc constant-expression node.
 */
function resolveDefaultValueNode(mixed $value, string $context): ConstExprNode
{
    return match (true) {
        is_string($value) => new ConstExprStringNode(
            $value,
            preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                ? ConstExprStringNode::DOUBLE_QUOTED
                : ConstExprStringNode::SINGLE_QUOTED,
        ),
        is_int($value) => new ConstExprIntegerNode((string) $value),
        is_float($value) && is_nan($value) => new ConstFetchNode('', 'NAN'),
        $value === INF => new ConstFetchNode('', 'INF'),
        // PHPDoc does not accept -INF, while this equivalent literal remains parseable.
        $value === -INF => new ConstExprFloatNode('-1.0E+999'),
        is_float($value) => new ConstExprFloatNode(
            json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
        ),
        $value === true => new ConstExprTrueNode,
        $value === false => new ConstExprFalseNode,
        $value === null => new ConstExprNullNode,
        $value instanceof UnitEnum => new ConstFetchNode('\\' . $value::class, $value->name),
        is_array($value) => resolveDefaultArrayNode($value, $context),
        default => throw new RuntimeException(sprintf(
            'Unable to render the default value for %s: object [%s] cannot be represented in a PHPDoc @method tag. Exclude the method with ignoredFacadeDocumenterMethods().',
            $context,
            get_debug_type($value),
        )),
    };
}

/**
 * Resolve an array into a PHPDoc constant-expression node.
 *
 * @param array<array-key, mixed> $value
 */
function resolveDefaultArrayNode(array $value, string $context): ConstExprArrayNode
{
    $isList = array_is_list($value);
    $items = [];

    foreach ($value as $key => $item) {
        $items[] = new ConstExprArrayItemNode(
            $isList ? null : resolveDefaultValueNode($key, $context),
            resolveDefaultValueNode($item, $context),
        );
    }

    return new ConstExprArrayNode($items);
}

class ReflectionClassDocblockContext
{
    /**
     * Create a class docblock context.
     *
     * @param ReflectionClass<object> $class
     */
    public function __construct(
        private ReflectionClass $class,
        public readonly ?ReflectionMethodDecorator $method = null,
    ) {
    }

    /**
     * Return the class that declares the docblock.
     *
     * @return ReflectionClass<object>
     */
    public function getDeclaringClass(): ReflectionClass
    {
        return $this->class;
    }

    /**
     * Return the class docblock.
     */
    public function getDocComment(): false|string
    {
        return $this->class->getDocComment();
    }

    /**
     * Return the source filename.
     */
    public function getFileName(): false|string
    {
        return $this->class->getFileName();
    }

    /**
     * Return the diagnostic context name.
     */
    public function getName(): string
    {
        return $this->class->getName();
    }

    /**
     * Return the source start line.
     */
    public function getStartLine(): false|int
    {
        return $this->class->getStartLine();
    }

    /**
     * Return the source class.
     *
     * @return ReflectionClass<object>
     */
    public function sourceClass(): ReflectionClass
    {
        return $this->method?->sourceClass() ?? $this->class;
    }
}

/**
 * @mixin ReflectionMethod
 */
class ReflectionMethodDecorator
{
    /**
     * Create a reflection method decorator.
     *
     * @param ReflectionClass<object> $sourceClass
     */
    public function __construct(
        private ReflectionMethod $method,
        private ReflectionClass $sourceClass,
    ) {
    }

    /**
     * Pass calls to the underlying reflection method.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->method->{$name}(...$arguments);
    }

    /**
     * Return the underlying reflection method.
     */
    public function toBase(): ReflectionMethod
    {
        return $this->method;
    }

    /**
     * Return the source class.
     *
     * @return ReflectionClass<object>
     */
    public function sourceClass(): ReflectionClass
    {
        return $this->sourceClass;
    }
}

class DynamicParameter
{
    /**
     * Create a new dynamic parameter.
     */
    public function __construct(private string $definition)
    {
    }

    /**
     * Return the parameter type.
     */
    public function getType(): null
    {
        return null;
    }

    /**
     * Return the parameter name.
     */
    public function getName(): string
    {
        return Str::of($this->definition)
            ->after('$')
            ->before(' ')
            ->toString();
    }

    /**
     * Determine whether the parameter is optional.
     */
    public function isOptional(): bool
    {
        return true;
    }

    /**
     * Determine whether the parameter is variadic.
     */
    public function isVariadic(): bool
    {
        return Str::contains($this->definition, " ...\${$this->getName()}");
    }

    /**
     * Determine whether a default value is available.
     */
    public function isDefaultValueAvailable(): bool
    {
        return true;
    }

    /**
     * Return the default value.
     */
    public function getDefaultValue(): null
    {
        return null;
    }
}

class UnresolvableType extends Exception
{
    public function __construct(public string $method, string $message)
    {
        parent::__construct($message);
    }
}
