<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\Generation\ScalarConversion;
use Hypervel\SdkGenerator\Generation\ScalarConversionKind;
use Hypervel\SdkGenerator\OpenApi\Model\ArrayShape;
use Hypervel\SdkGenerator\OpenApi\Model\DiscriminatorCases;
use Hypervel\SdkGenerator\OpenApi\Model\ObjectShape;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaPath;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use InvalidArgumentException;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Dumper;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\PhpNamespace;
use stdClass;

use function array_all;
use function array_any;
use function array_column;
use function array_diff;
use function array_intersect;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function json_encode;
use function preg_match;
use function serialize;
use function sort;
use function spl_object_id;
use function str_repeat;
use function str_replace;

class ValueRenderer
{
    private ScalarRenderer $scalars;

    /** @var array<string, string> */
    private array $methods = [];

    /** @var array<string, true> */
    private array $helpers = [];

    /**
     * Render value conversion in one generated class without runtime schema metadata.
     */
    public function __construct(
        private readonly GenerationContext $context,
        private readonly PhpNamespace $namespace,
        private readonly ClassType $class,
    ) {
        $this->scalars = new ScalarRenderer($namespace, $context->model->definition->package->namespace, $context->model->definition->types);
    }

    /**
     * Return only the shared narrowers referenced by this artifact.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_values(array_unique([...array_keys($this->helpers), ...$this->scalars->helpers()]));
    }

    /**
     * Render a hydration expression with a precise native and documented result.
     */
    public function hydrate(?SchemaUse $use, string $value, string $pointer): string
    {
        return $this->expression($use, $value, $pointer, false);
    }

    /**
     * Extract literal response members before applying the selected leaf conversion.
     */
    public function hydratePath(SchemaPath $path, string $value, string $pointer, SourcePointer $location, ?string $whenMissing = null): string
    {
        if ($path->segments === [] && $path->opaqueType === null) {
            return $this->hydrate($path->schema, $value, $pointer);
        }

        $key = 'path:' . spl_object_id($path) . ':' . $whenMissing;

        if (! isset($this->methods[$key])) {
            $name = 'hydrateValue' . (count($this->methods) + 1);
            $this->methods[$key] = $name;
            $type = $this->context->types->path($path);
            $method = $this->class->addMethod($name)->setPrivate()->setStatic()->setReturnType($type->signature($this->namespace));
            $method->addComment('Extract and hydrate the selected response value.');
            $method->addParameter('value')->setType('mixed');
            $method->addParameter('pointer')->setType('string');

            if ($type->doc !== (new PhpType($type->native))->doc) {
                $method->addComment('@return ' . $type->document($this->namespace));
            }

            $body = $this->extractPath($path, $whenMissing);
            $body .= $path->opaqueType === null
                ? 'return ' . $this->hydrate($path->schema, '$value', '$pointer') . ';'
                : $this->scalars->hydrateMapping($path->opaqueType, $location);
            $method->setBody($body);
        }

        return 'self::' . $this->methods[$key] . "({$value}, {$pointer})";
    }

    /**
     * Read a compiled path while letting pagination define its missing-value result.
     */
    public function extractPath(SchemaPath $path, ?string $whenMissing = null): string
    {
        $body = '';

        foreach ($path->segments as $index => $segment) {
            $object = $path->containers[$index] === 'object';
            $helper = $this->wire($object ? 'object' : 'list');
            $member = self::literal($object ? (string) $segment : $segment);
            $exists = $object ? "property_exists(\$value, {$member})" : "array_key_exists({$member}, \$value)";
            $body .= "\$value = {$helper}(\$value, \$pointer);\n\$pointer = " . self::pointer('$pointer', $segment) . ";\n\n";
            $body .= "if (! {$exists}) {\n    " . ($whenMissing ?? $this->failure('Missing required value', false)) . "\n}\n\n";
            $access = $object && Helpers::isIdentifier((string) $segment) ? (string) $segment : '{' . $member . '}';
            $body .= $object ? "\$value = \$value->{$access};\n\n" : "\$value = \$value[{$member}];\n\n";
        }

        return $body;
    }

    /**
     * Render serialization while retaining the caller's nested error pointer.
     */
    public function serialize(?SchemaUse $use, string $value, string $pointer): string
    {
        return $this->expression($use, $value, $pointer, true);
    }

    /**
     * Reuse native property guarantees without bypassing container or adapter conversion.
     */
    public function serializeProperty(?SchemaUse $use, string $value, string $pointer): string
    {
        if ($use === null) {
            return $this->serialize(null, $value, $pointer);
        }

        $conversions = $this->context->scalarConversions($use);
        $node = $this->context->schema($use);

        if ($this->directDto($node) !== null) {
            return $value . '->toWire(' . $pointer . ')';
        }

        if ($node->object === null && $node->array === null && $node->discriminators === [] && count($conversions) === 1
            && ($node->alternatives === [] || $this->context->types->containerAlternatives($use) === [])) {
            $conversion = $conversions[0];

            if ($conversion->kind === ScalarConversionKind::Native && $conversion->kinds !== null
                && array_diff($conversion->kinds, ['null', 'boolean', 'integer', 'string']) === []) {
                return $value;
            }

            if ($conversion->kind === ScalarConversionKind::Date) {
                return $this->scalars->date($conversion, $value);
            }

            if ($conversion->kind === ScalarConversionKind::Enum) {
                $class = $this->context->classes->get($conversion->node->composition->use);
                // @phpstan-ignore property.nonObject (a class is declared for every backed enum)
                $name = $this->import($class->className);

                // @phpstan-ignore property.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
                return $conversion->node->enum->mode === EnumMode::Open
                    ? "({$value} instanceof {$name} ? {$value}->value : {$value})" : $value . '->value';
            }
        }

        return $this->serialize($use, $value, $pointer);
    }

    /**
     * Check concrete case tags against the original or serialized wire object.
     *
     * @param list<string> $present
     * @param array<array-key, ?SchemaUse> $serializedProperties fields converted by this DTO, not a replaceable serializer
     */
    public function requirements(SchemaNode $node, string $data, string $pointer, bool $input, array $present = [], array $serializedProperties = []): string
    {
        $body = '';
        $checked = [];

        foreach ($node->discriminators as $discriminator) {
            if ($discriminator->requirement !== null) {
                $name = $discriminator->discriminator->property;
                $tags = $discriminator->requirement->tags;
                sort($tags, SORT_STRING);
                $key = json_encode([$name, $tags], JSON_THROW_ON_ERROR);

                if (isset($checked[$key])) {
                    continue;
                }

                $checked[$key] = true;
                $body .= $this->tagCheck($node, $discriminator, $discriminator->requirement->tags, $data, $pointer, $input, in_array($name, $present, true), $serializedProperties[$name] ?? null);
                $present[] = $name;
            }
        }

        return $body;
    }

    /**
     * Build an escaped child pointer from a literal wire member.
     */
    public static function pointer(string $pointer, string|int $name): string
    {
        return $pointer . ' . ' . self::literal('/' . str_replace(['~', '/'], ['~0', '~1'], (string) $name));
    }

    /**
     * Quote generated PHP values with the same structured generator as declarations.
     */
    public static function literal(mixed $value, int $indent = 0): string
    {
        $dumper = new Dumper;
        $dumper->indentation = '    ';

        return str_replace("\n", "\n" . str_repeat(' ', $indent), $dumper->dump($value));
    }

    /**
     * Inline simple reads and keep complex conversion methods shared within the artifact.
     */
    private function expression(?SchemaUse $use, string $value, string $pointer, bool $input, ?string $suppressedOwner = null): string
    {
        if ($use === null) {
            $key = $input ? 'unconstrained-input' : 'unconstrained-output';

            if (! isset($this->methods[$key])) {
                $name = ($input ? 'serializeValue' : 'hydrateValue') . (count($this->methods) + 1);
                $this->methods[$key] = $name;
                $method = $this->class->addMethod($name)->setPrivate()->setStatic()->setReturnType('mixed');
                $method->addComment($input ? 'Serialize an unconstrained JSON value.' : 'Read an unconstrained JSON value.');
                $method->addParameter('value')->setType('mixed');
                $method->addParameter('pointer')->setType('string');
                $method->setBody($this->scalars->unconstrained($input));
            }

            return 'self::' . $this->methods[$key] . "({$value}, {$pointer})";
        }

        $node = $this->context->schema($use);
        $conversions = $this->context->scalarConversions($use);

        if (! $input && ($class = $this->directDto($node)) !== null) {
            return $this->import($class) . '::fromWire(get_object_vars(' . $this->wire('object') . "({$value}, {$pointer})), {$pointer})";
        }

        if ($node->discriminators === [] && count($conversions) === 1
            && $conversions[0]->kind === ScalarConversionKind::Native && $conversions[0]->kinds === null) {
            return $this->expression(null, $value, $pointer, $input);
        }

        if ($node->object === null && $node->array === null && $node->discriminators === [] && count($conversions) === 1
            && ($node->alternatives === [] || $this->context->types->containerAlternatives($use) === [])) {
            $conversion = $conversions[0];

            if (! $input && $conversion->kind === ScalarConversionKind::Native && count($conversion->kinds ?? []) === 1
                && ! in_array($conversion->kinds[0], ['null', 'object', 'array'], true)) {
                return $this->wire($conversion->kinds[0]) . "({$value}, {$pointer})";
            }

            if (! $input && $conversion->kind === ScalarConversionKind::Date) {
                return $this->wire($conversion->format === 'date' ? 'date' : 'dateTime') . "({$value}, {$pointer})";
            }
        }

        $key = serialize([$use->key(), $input, $suppressedOwner]);

        if (! isset($this->methods[$key])) {
            $name = ($input ? 'serializeValue' : 'hydrateValue') . (count($this->methods) + 1);
            $this->methods[$key] = $name;
            $method = $this->class->addMethod($name)->setPrivate()->setStatic();
            $method->addComment($input ? 'Serialize a nested input value.' : 'Hydrate a nested wire value.');
            $method->addParameter('value')->setType('mixed');
            $method->addParameter('pointer')->setType('string');
            $type = $input ? PhpType::union(
                $this->wireType($node->types),
                ...array_map(fn (ScalarConversion $conversion): PhpType => $this->wireType($conversion->kinds), $conversions),
            ) : $this->context->types->resolve($use);
            $method->setReturnType($type->signature($this->namespace));

            if ($type->doc !== (new PhpType($type->native))->doc) {
                $method->addComment('@return ' . $type->document($this->namespace));
            }

            $method->setBody($this->body($node, $input, $suppressedOwner));
        }

        return 'self::' . $this->methods[$key] . "({$value}, {$pointer})";
    }

    /**
     * Select one conversion before entering a container or calling an adapter.
     */
    private function body(SchemaNode $node, bool $input, ?string $suppressedOwner): string
    {
        $use = $node->composition->use;
        $conversions = $this->context->scalarConversions($use);
        $containers = $this->context->types->containerAlternatives($use);
        $branches = [];

        if ($node->object === null && $node->array === null && $node->discriminators === [] && $containers === [] && count($conversions) === 1) {
            return $input ? $this->scalars->serialize($conversions[0]) : $this->scalars->hydrate($conversions[0]);
        }

        foreach ($conversions as $conversion) {
            $condition = $input && $conversion->kind !== ScalarConversionKind::Native
                ? $this->phpCondition($conversion->type->native)
                : $this->scalars->condition($conversion->kinds ?? ['null', 'boolean', 'number', 'string', 'array', 'object']);

            if ($input && $conversion->kind === ScalarConversionKind::Native && $conversion->kinds === null) {
                $condition = $this->scalars->condition(['null', 'boolean', 'number', 'string', 'object']) . ' || is_array($value)';
            }

            $branches[] = [$condition, $this->scalarBranch($conversion, $input), $this->inputKinds($conversion->type->native)];
        }

        foreach ($containers as $alternative) {
            $type = $this->context->types->resolve($alternative)->native;
            $kinds = array_values(array_intersect(['object', 'array'], $this->context->schema($alternative)->types ?? []));
            $condition = $input
                ? $this->phpCondition($type, containersOnly: true)
                : $this->scalars->condition($kinds);
            $branches[] = [$condition, 'return ' . $this->expression($alternative, '$value', '$pointer', $input) . ';', array_values(array_intersect($this->inputKinds($type), ['object', 'array']))];
        }

        $unconstrained = array_any($conversions, static fn (ScalarConversion $conversion): bool => $conversion->kind === ScalarConversionKind::Native && $conversion->kinds === null);

        $dispatch = null;

        if ($node->external === null && ! $unconstrained) {
            foreach ($node->discriminators as $discriminator) {
                if ($discriminator->requirement?->group === null && $discriminator->cases !== []
                    && $discriminator->owner->address->key() !== $suppressedOwner) {
                    $dispatch = $discriminator;
                }
            }

            if ($dispatch !== null) {
                $branches[] = $this->dispatch($node, $dispatch, $input);
            } elseif ($node->object !== null) {
                $class = $this->context->classes->get($use);
                $condition = $input
                    ? ($class === null ? 'is_array($value)' : '$value instanceof ' . $this->import($class->className))
                    : '$value instanceof ' . $this->import(stdClass::class);
                $body = $class === null ? $this->map($node, $node->object, $input) : ($input
                    ? 'return $value->toWire($pointer);'
                    : 'return ' . $this->import($class->className) . '::fromWire(get_object_vars($value), $pointer);');
                $branches[] = [$condition, $body, [$class === null ? 'array' : 'object']];
            }

            if ($node->array !== null) {
                $branches[] = ['is_array($value) && array_is_list($value)', $this->sequence($node, $node->array, $input), ['array']];
            }
        }

        if (count($branches) === 1) {
            [$condition, $body] = $branches[0];

            return $input && $dispatch !== null ? $body
                : 'if (' . $this->negate($condition) . ") {\n    " . $this->failure('Unexpected value type', $input) . "\n}\n\n" . $body;
        }

        $body = '';

        $checkAmbiguity = $input && $this->overlap(array_column($branches, 2));

        if ($checkAmbiguity) {
            $conditions = array_map(static fn (array $branch): string => '(int) (' . $branch[0] . ')', $branches);
            $body = 'if (' . implode(' + ', $conditions) . " !== 1) {\n    " . $this->failure('Ambiguous or incompatible input value', true) . "\n}\n\n";
        }

        foreach ($branches as $index => [$condition, $conversion]) {
            if ($checkAmbiguity && $index === array_key_last($branches)) {
                return $body . $conversion;
            }

            $body .= "if ({$condition}) {\n" . $this->indent($conversion) . "\n}\n\n";
        }

        return $body . $this->failure('Unexpected value type', $input);
    }

    /**
     * Find an ordinary DTO whose factory owns all nested conversion.
     */
    private function directDto(SchemaNode $node): ?string
    {
        if ($node->types !== ['object'] || $node->object === null || $node->external !== null
            || $node->alternatives !== [] || $node->discriminators !== []) {
            return null;
        }

        return $this->context->classes->get($node->composition->use)?->className;
    }

    /**
     * Convert an already selected scalar without repeating its dispatch predicate.
     */
    private function scalarBranch(ScalarConversion $conversion, bool $input): string
    {
        if ($conversion->kind === ScalarConversionKind::Native) {
            if ($conversion->kinds === null) {
                return $input ? 'return is_array($value) && ! array_is_list($value) ? (object) $value : $value;' : 'return $value;';
            }

            if ($conversion->kinds === ['null']) {
                return 'return null;';
            }

            if (in_array('number', $conversion->kinds ?? [], true)) {
                return 'return is_int($value) ? (float) $value : $value;';
            }

            if (in_array('integer', $conversion->kinds ?? [], true)) {
                return 'return is_float($value) ? (int) $value : $value;';
            }

            return 'return $value;';
        }

        $key = serialize(['scalar', $conversion->node->composition->use->key(), $conversion->kind->name, $input, $conversion->kinds]);

        if (! isset($this->methods[$key])) {
            $name = ($input ? 'serializeValue' : 'hydrateValue') . (count($this->methods) + 1);
            $this->methods[$key] = $name;
            $method = $this->class->addMethod($name)->setPrivate()->setStatic();
            $method->addComment($input ? 'Serialize the selected scalar value.' : 'Hydrate the selected scalar value.');
            $method->addParameter('value')->setType('mixed');
            $method->addParameter('pointer')->setType('string');
            $type = $input ? $this->wireType($conversion->kinds) : $conversion->type;
            $method->setReturnType($type->signature($this->namespace));

            if ($type->doc !== (new PhpType($type->native))->doc) {
                $method->addComment('@return ' . $type->document($this->namespace));
            }

            $method->setBody($input ? $this->scalars->serialize($conversion) : $this->scalars->hydrate($conversion));
        }

        $call = 'self::' . $this->methods[$key] . '($value, $pointer)';
        $node = $conversion->node;

        if ($node->external !== null && $node->discriminators !== []) {
            if ($input) {
                return "\$result = {$call};\n\$data = get_object_vars(" . $this->serializedObject('$result', $conversion->kinds) . ");\n\n"
                    . $this->requirements($node, '$data', '$pointer', true) . 'return $result;';
            }

            return '$data = get_object_vars(' . $this->wire('object') . "(\$value, \$pointer));\n\n"
                . $this->requirements($node, '$data', '$pointer', false) . "return {$call};";
        }

        return "return {$call};";
    }

    /**
     * Convert map members without losing empty-object or literal-key semantics.
     */
    private function map(SchemaNode $node, ObjectShape $shape, bool $input): string
    {
        $use = $node->composition->use;
        // @phpstan-ignore argument.type (an object that forbids additional properties gets a class, so a map never does)
        $child = SchemaUse::fromConstraints($shape->additionalProperties, $use->direction, $use->inline);
        $body = $input ? '' : '$value = get_object_vars($value);' . "\n\n";

        foreach ($shape->required as $name) {
            $body .= $this->presence($name, '$value', '$pointer', $input);
        }

        if (! $input) {
            $body .= $this->requirements($node, '$value', '$pointer', false, $shape->required);
        }

        $conversion = $this->expression($child, '$item', '$itemPointer', $input);
        $body .= "\$result = [];\n\nforeach (\$value as \$key => \$item) {\n"
            . "    \$itemPointer = \$pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) \$key);\n";

        if ($shape->excluded !== []) {
            $excluded = self::literal($shape->excluded);
            $action = $input ? $this->failure('Forbidden map key', true, '$itemPointer') : 'continue;';
            $body .= "    if (in_array((string) \$key, {$excluded}, true)) {\n        {$action}\n    }\n\n";
        }

        $body .= "    \$result[\$key] = {$conversion};\n}\n\n";

        if ($input) {
            $body .= $this->requirements($node, '$result', '$pointer', true);
        }

        return $body . ($input ? 'return (object) $result;' : 'return $result;');
    }

    /**
     * Convert tuple positions and trailing items without inventing required positions.
     */
    private function sequence(SchemaNode $node, ArrayShape $shape, bool $input): string
    {
        $use = $node->composition->use;
        $body = '$result = [];' . "\n\n";

        foreach ($shape->prefixItems as $index => $constraints) {
            $child = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
            $expression = $this->expression($child, "\$value[{$index}]", self::pointer('$pointer', $index), $input);
            $body .= "if (array_key_exists({$index}, \$value)) {\n    \$result[] = {$expression};\n}\n\n";
        }

        $start = count($shape->prefixItems);

        if ($shape->items === false) {
            $body .= "if (count(\$value) > {$start}) {\n    " . $this->failure('Unexpected tuple position', $input, name: $start) . "\n}\n\n";
        } else {
            $child = SchemaUse::fromConstraints($shape->items, $use->direction, $use->inline);
            $expression = $this->expression($child, '$value[$index]', "\$pointer . '/' . \$index", $input);
            $body .= "for (\$index = {$start}, \$count = count(\$value); \$index < \$count; ++\$index) {\n    \$result[] = {$expression};\n}\n\n";
        }

        if (! $input && $shape->prefixItems !== []) {
            $body .= '/** @var ' . $this->context->types->resolve($use)->document($this->namespace) . ' $result */' . "\n";
        }

        return $body . 'return $result;';
    }

    /**
     * Select discriminator cases without trial hydration or first-match input serializers.
     *
     * @return array{string, string, list<string>}
     */
    private function dispatch(SchemaNode $node, DiscriminatorCases $discriminator, bool $input): array
    {
        $use = $node->composition->use;
        $groups = [];

        foreach ($discriminator->cases as $tag => $case) {
            $key = $case->key();
            $groups[$key]['use'] = $case;
            $groups[$key]['tags'][] = (string) $tag;
        }

        if ($discriminator->concreteTags !== []) {
            $groups[$use->key()] = ['use' => $use, 'tags' => $discriminator->concreteTags];
        }

        $owner = $discriminator->owner->address->key();
        $body = '';
        $branches = [];

        if (! $input) {
            $body = '$data = get_object_vars($value);' . "\n\n"
                . $this->presence($discriminator->discriminator->property, '$data', '$pointer', false);
            $tag = self::literal($discriminator->discriminator->property);
            $tagPointer = self::pointer('$pointer', $discriminator->discriminator->property);
            $body .= '$tag = ' . $this->wire('tag') . "(\$data[{$tag}], {$tagPointer});\n\n";
        }

        foreach ($groups as $group) {
            $case = $group['use'];
            $caseNode = $this->context->schema($case);
            $class = $this->context->classes->get($case);
            $sameOwner = array_any($caseNode->discriminators, static fn (DiscriminatorCases $entry): bool => $entry->requirement?->group === null && $entry->owner->address->key() === $owner);
            $type = $sameOwner && $class !== null ? $class->className : $this->context->types->resolve($case)->native;
            $condition = $input ? $this->phpCondition($type, containersOnly: true) : 'in_array($tag, ' . self::literal($group['tags']) . ', true)';
            $expression = $this->expression($case, '$value', '$pointer', $input, $owner);
            $conversion = 'return ' . $expression . ';';

            if ($input) {
                $conversion = "\$result = {$expression};\n\$data = get_object_vars(" . $this->serializedObject('$result', $caseNode->types) . ");\n\n"
                    . $this->tagCheck($caseNode, $discriminator, $group['tags'], '$data', '$pointer', true)
                    . 'return $result;';
            }

            $branches[] = [$condition, $conversion, array_values(array_intersect($this->inputKinds($type), ['object', 'array']))];
        }

        $condition = $input ? implode(' || ', array_column($branches, 0)) : '$value instanceof ' . $this->import(stdClass::class);
        $kinds = array_values(array_unique(array_merge(...array_column($branches, 2))));
        $checkAmbiguity = $input && $this->overlap(array_column($branches, 2));

        if ($checkAmbiguity) {
            $conditions = array_map(static fn (array $branch): string => '(int) (' . $branch[0] . ')', $branches);
            $body .= 'if (' . implode(' + ', $conditions) . " !== 1) {\n    " . $this->failure('Ambiguous or incompatible discriminator case', true) . "\n}\n\n";
        }

        foreach ($branches as $index => [$matches, $conversion]) {
            if ($checkAmbiguity && $index === array_key_last($branches)) {
                return [$condition, $body . $conversion, $kinds];
            }

            $body .= "if ({$matches}) {\n" . $this->indent($conversion) . "\n}\n\n";
        }

        return [$condition, $body . $this->failure('Unknown discriminator value', $input, name: $discriminator->discriminator->property), $kinds];
    }

    /**
     * Require a selected tag unless input direction deliberately omitted that field.
     *
     * @param list<string> $tags
     */
    private function tagCheck(SchemaNode $node, DiscriminatorCases $discriminator, array $tags, string $data, string $pointer, bool $input, bool $present = false, ?SchemaUse $serializedProperty = null): string
    {
        $name = $discriminator->discriminator->property;

        if ($input && in_array($name, $node->object->directionExcluded ?? [], true)) {
            return '';
        }

        if ($input && $node->object !== null && (in_array($name, $node->object->excluded, true)
            || (! isset($node->object->properties[$name]) && $node->object->additionalProperties === false))) {
            throw new GenerationException("Discriminator property [{$name}] is forbidden at [{$discriminator->owner->node->location}]. Correct the source or map the enclosing value.");
        }

        $value = $data . '[' . self::literal($name) . ']';
        $tagPointer = self::pointer($pointer, $name);
        $body = $present ? '' : $this->presence($name, $data, $pointer, $input);

        if ($input) {
            $conversions = $serializedProperty === null ? [] : $this->context->scalarConversions($serializedProperty);
            $conversion = count($conversions) === 1 ? $conversions[0] : null;
            $kinds = $serializedProperty === null ? null : $this->context->schema($serializedProperty)->types;

            // @phpstan-ignore property.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
            if ($conversion?->kind === ScalarConversionKind::Enum && $conversion->node->enum->mode === EnumMode::Native
                && $kinds !== null && ! in_array('null', $kinds, true)
                // @phpstan-ignore method.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping), property.nonObject (a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping)
                && array_all($conversion->node->enum->values, static fn ($member): bool => in_array((string) $conversion->node->enum->caseValue($member), $tags, true))) {
                return $body;
            }

            $body .= "\$tag = {$value};\n\n";

            if ($kinds !== null && array_diff($kinds, ['null', 'string', 'integer', 'boolean', 'number']) === []) {
                if (in_array('null', $kinds, true)) {
                    $body .= "if (\$tag === null) {\n    " . $this->failure('Invalid discriminator tag', true, $pointer, $name) . "\n}\n\n";
                }
            } else {
                $body .= "if (! (is_string(\$tag) || is_int(\$tag) || is_bool(\$tag) || (is_float(\$tag) && is_finite(\$tag)))) {\n    "
                    . $this->failure('Invalid discriminator tag', true, $pointer, $name) . "\n}\n\n";
            }

            $scalarKinds = $kinds === null ? null : array_values(array_diff($kinds, ['null']));
            if ($scalarKinds !== ['string']) {
                $body .= '$tag = ' . ($scalarKinds === null || in_array('string', $scalarKinds, true) ? 'is_string($tag) ? $tag : ' : '')
                    . "json_encode(\$tag, JSON_THROW_ON_ERROR);\n\n";
            }
        } else {
            $body .= '$tag = ' . $this->wire('tag') . "({$value}, {$tagPointer});\n\n";
        }

        return $body . 'if (! in_array($tag, ' . self::literal($tags) . ", true)) {\n    "
            . $this->failure('Unexpected discriminator tag', $input, $pointer, $name) . "\n}\n\n";
    }

    /**
     * Emit a required-key check independently of the value's nullable type.
     */
    public function presence(string $name, string $data, string $pointer, bool $input): string
    {
        return 'if (! array_key_exists(' . self::literal($name) . ", {$data})) {\n    "
            . $this->failure('Missing required value', $input, $pointer, $name) . "\n}\n\n";
    }

    /**
     * Match native input alternatives using assignability rather than exact class names.
     */
    private function phpCondition(string $type, bool $containersOnly = false): string
    {
        $conditions = [];

        foreach (explode('|', $type) as $member) {
            if ($containersOnly && in_array($member, ['null', 'bool', 'int', 'float', 'string'], true)) {
                continue;
            }

            $conditions[] = match ($member) {
                'mixed' => $containersOnly ? 'is_array($value) || $value instanceof ' . $this->import(stdClass::class) : 'true',
                'null' => '$value === null', 'bool' => 'is_bool($value)',
                'int' => 'is_int($value)', 'float' => '(is_int($value) || is_float($value))',
                'string' => 'is_string($value)', 'array' => 'is_array($value)',
                default => '$value instanceof ' . $this->import($member),
            };
        }

        return implode(' || ', $conditions);
    }

    /**
     * Compare broad PHP carriers without guessing whether two classes can share a subtype.
     *
     * @return list<string>
     */
    private function inputKinds(string $type): array
    {
        $kinds = [];

        foreach (explode('|', $type) as $member) {
            array_push($kinds, ...match ($member) {
                'mixed' => ['null', 'bool', 'int', 'float', 'string', 'array', 'object'],
                'float' => ['int', 'float'],
                'null', 'bool', 'int', 'string', 'array' => [$member],
                default => ['object'],
            });
        }

        return array_values(array_unique($kinds));
    }

    /**
     * Emit ambiguity checks only when different branches can accept the same PHP carrier.
     *
     * @param list<list<string>> $branches
     */
    private function overlap(array $branches): bool
    {
        $seen = [];

        foreach ($branches as $kinds) {
            if (array_intersect($seen, $kinds) !== []) {
                return true;
            }

            array_push($seen, ...$kinds);
        }

        return false;
    }

    /**
     * Parenthesize compound conditions while keeping simple generated guards readable.
     */
    private function negate(string $condition): string
    {
        return preg_match('/\Ais_[a-z_]+\(\$value\)\z/', $condition)
            ? '! ' . $condition : '! (' . $condition . ')';
    }

    /**
     * Require an object from a selected serializer before inspecting its tag.
     *
     * @param null|list<string> $kinds
     */
    private function serializedObject(string $value, ?array $kinds): string
    {
        if ($kinds === ['object']) {
            return $value;
        }

        return '(' . $value . ' instanceof ' . $this->import(stdClass::class) . ' ? ' . $value
            . ' : throw new ' . $this->import(InvalidArgumentException::class) . "('Expected object at [' . \$pointer . '].'))";
    }

    /**
     * Describe encoded wire values independently of their application input types.
     *
     * @param null|list<string> $kinds
     */
    private function wireType(?array $kinds): PhpType
    {
        if ($kinds === null) {
            return new PhpType('mixed');
        }

        $types = array_map(static fn (string $kind): PhpType => match ($kind) {
            'object' => new PhpType(stdClass::class),
            'array' => PhpType::listOf(new PhpType('mixed')),
            'integer' => new PhpType('int'),
            'number' => new PhpType('float'),
            'boolean' => new PhpType('bool'),
            default => new PhpType($kind),
        }, $kinds);

        return $types === [] ? new PhpType('never') : PhpType::union(...$types);
    }

    /**
     * Reference an SDK-local narrower and record its required artifact.
     */
    private function wire(string $method): string
    {
        $this->helpers[$method] = true;

        return $this->import($this->context->model->definition->package->namespace . '\Support\Wire') . '::' . $method;
    }

    /**
     * Import a class in the artifact's scope.
     */
    private function import(string $class): string
    {
        return Imports::add($this->namespace, $class);
    }

    /**
     * Emit the conversion direction's public error with its wire pointer.
     */
    private function failure(string $message, bool $input, string $pointer = '$pointer', string|int|null $name = null): string
    {
        $class = $this->import($input ? InvalidArgumentException::class : $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');

        $suffix = ($name === null ? '' : '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $name)) . '].';

        return 'throw new ' . $class . '(' . self::literal($message . ' at [') . " . {$pointer} . " . self::literal($suffix) . ');';
    }

    /**
     * Indent a generated block without changing its statements.
     */
    private function indent(string $body): string
    {
        return '    ' . str_replace("\n", "\n    ", $body);
    }
}
