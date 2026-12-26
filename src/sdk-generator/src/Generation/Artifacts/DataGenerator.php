<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\Generation\SchemaClass;
use Hypervel\SdkGenerator\OpenApi\Model\ObjectShape;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\Rendering\SchemaDocumentation;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use InvalidArgumentException;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\PhpNamespace;
use SensitiveParameter;
use stdClass;

use function array_any;
use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_scalar;
use function is_string;
use function json_encode;
use function rtrim;
use function uksort;

class DataGenerator
{
    /** @var array<string, true> */
    private array $helpers = [];

    /**
     * Generate data declarations from the shared naming and conversion context.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Return wire helpers used by the generated data declarations.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }

    /**
     * Render direct construction and wire methods without Data's application conversion pipeline.
     */
    public function generate(SchemaClass $schema): GeneratedType
    {
        $namespace = new PhpNamespace(Helpers::extractNamespace($schema->className));
        $namespace->addUse(Data::class);
        $class = $namespace->addClass(Helpers::extractShortName($schema->className))->setExtends(Data::class);
        $documentation = $schema->documentation;

        $comments = array_filter([$documentation->description, $documentation->presence, $documentation->deprecated ? '@deprecated' : null], static fn (?string $comment): bool => $comment !== null);

        if ($comments !== []) {
            $class->addComment(implode("\n\n", $comments));
        }

        $node = $schema->node;
        /** @var ObjectShape $shape A data class is declared for an object schema. */
        $shape = $node->object;
        $use = $node->composition->use;
        $bag = $shape->additionalProperties === false ? null
            : $this->context->names->resolve('additional properties', NameKind::Property, $schema->primary->node);

        if ($bag !== null && in_array($bag, $schema->properties, true)) {
            throw new GenerationException("Additional-property bag [{$bag}] collides with a declared property on [{$schema->className}]. Configure a property naming override.");
        }

        $constructor = $class->addMethod('__construct')->addComment('Create the data object.');
        $properties = $schema->properties;
        $defaults = $schema->input === null ? [] : $this->tagDefaults($this->context->schema($schema->input), $namespace);
        uksort($properties, static fn (string|int $left, string|int $right): int => (int) (in_array((string) $right, $shape->required, true) && ! isset($defaults[$right]))
            <=> (int) (in_array((string) $left, $shape->required, true) && ! isset($defaults[$left])));

        foreach ($properties as $wireName => $property) {
            $child = SchemaUse::fromConstraints($shape->properties[$wireName], $use->direction, $use->inline);
            $required = in_array((string) $wireName, $shape->required, true);
            $type = $this->context->types->property($child, $required);
            $parameter = $constructor->addPromotedParameter($property)->setPublic()->setType($type->signature($namespace))->setReadOnly($schema->output !== null);

            if (isset($defaults[$wireName])) {
                $parameter->setDefaultValue($defaults[$wireName]);
            } elseif (! $required) {
                if ($use->direction === SchemaDirection::Input) {
                    $namespace->addUse(Optional::class);
                    $parameter->setDefaultValue(new Literal('new ' . $namespace->simplifyName(Optional::class)));
                } else {
                    $parameter->setDefaultValue(null);
                }
            }

            $childNode = $this->context->schema($child);
            $childClass = $this->context->classes->get($child);
            $metadata = SchemaDocumentation::occurrence($childNode, $childClass->primary ?? $child->source, $childClass !== null);
            $documentationType = $type->document($namespace);
            if ($metadata->description !== null || $type->doc !== (new PhpType($type->native))->doc) {
                $constructor->addComment('@param ' . $documentationType . ' $' . $property . ($metadata->description === null ? '' : ' ' . $metadata->description));
            }

            if ($metadata->deprecated) {
                $parameter->addComment('@deprecated');
            }

            if (array_any($childNode->composition->branches, static fn (Schema $branch): bool => $branch->format === 'password')) {
                $namespace->addUse(SensitiveParameter::class);
                $parameter->addAttribute(SensitiveParameter::class);
            }
        }

        if ($bag !== null) {
            $child = SchemaUse::fromConstraints($shape->additionalProperties, $use->direction, $use->inline);
            $type = PhpType::mapOf($this->context->types->resolve($child));
            $constructor->addPromotedParameter($bag, [])->setPublic()->setType('array')->setReadOnly($schema->output !== null);
            $constructor->addComment('@param ' . $type->document($namespace) . ' $' . $bag);
        }

        $values = new ValueRenderer($this->context, $namespace, $class);

        if ($schema->output !== null) {
            $method = $class->addMethod('fromWire')->setPublic()->setStatic()->setReturnType('self');
            $method->addComment('Hydrate the provider response at the given wire pointer.')->addComment('@param array<array-key, mixed> $data');
            $method->addParameter('data')->setType('array');
            $method->addParameter('pointer')->setType('string');
            $method->setBody($this->hydrate($this->context->schema($schema->output), $properties, $bag, $values));
        }

        if ($schema->input !== null) {
            $namespace->addUse(stdClass::class);
            $method = $class->addMethod('toWire')->setPublic()->setReturnType(stdClass::class);
            $method->addComment('Serialize provider fields independently of application transformations.');
            $method->addParameter('pointer', '')->setType('string');
            $method->setBody($this->serialize($this->context->schema($schema->input), $properties, $bag, $values, $namespace));
        }

        foreach ($values->helpers() as $helper) {
            $this->helpers[$helper] = true;
        }

        return new GeneratedType(ArtifactKind::Data, $schema->className, $schema->path, $namespace, $class, $schema->primary->node, schemaId: $schema->primary->address->key());
    }

    /**
     * Default a required tag only when its value and retained requirements select one literal.
     *
     * @return array<array-key, bool|float|int|Literal|string>
     */
    private function tagDefaults(SchemaNode $node, PhpNamespace $namespace): array
    {
        $defaults = [];
        $requirements = [];
        /** @var ObjectShape $shape A data class is declared for an object schema. */
        $shape = $node->object;
        $use = $node->composition->use;

        foreach ($node->discriminators as $discriminator) {
            $requirement = $discriminator->requirement;

            if ($requirement === null
                || ! in_array($requirement->property, $shape->required, true)
                || ! isset($shape->properties[$requirement->property])) {
                continue;
            }

            $requirements[$requirement->property] = isset($requirements[$requirement->property])
                ? array_values(array_intersect($requirements[$requirement->property], $requirement->tags))
                : $requirement->tags;
        }

        foreach ($requirements as $name => $tags) {
            $child = SchemaUse::fromConstraints($shape->properties[$name], $use->direction, $use->inline);
            $childNode = $this->context->schema($child);
            $enum = $childNode->enum;

            if ($childNode->external !== null || count(array_diff($childNode->types ?? [], ['null'])) !== 1) {
                continue;
            }

            if ($enum === null) {
                if (count($tags) === 1 && in_array($this->context->types->resolve($child)->native, ['string', 'string|null'], true)) {
                    $defaults[$name] = $tags[0];
                }

                continue;
            }

            $matches = [];

            foreach ($enum->values as $literal) {
                $value = $literal->value;

                if (is_scalar($value) && in_array(is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR), $tags, true)) {
                    $matches[] = [$literal, $value];
                }
            }

            if (count($matches) !== 1) {
                continue;
            }

            [$literal, $value] = $matches[0];

            if ($enum->backingType !== null) {
                // @phpstan-ignore property.nonObject (a class is declared for every backed enum)
                $class = $this->context->classes->get($child)->className;
                $namespace->addUse($class);
                $case = $this->context->names->resolve((string) $enum->caseValue($literal), NameKind::EnumCase, $literal);
                $value = new Literal($namespace->simplifyName($class) . '::' . $case);
            } elseif (in_array('integer', $enum->types, true)) {
                $value = (int) $value;
            }

            $defaults[$name] = $value;
        }

        return $defaults;
    }

    /**
     * Narrow every required, optional and additional response value before construction.
     *
     * @param array<array-key, string> $properties
     */
    private function hydrate(SchemaNode $node, array $properties, ?string $bag, ValueRenderer $values): string
    {
        $use = $node->composition->use;
        /** @var ObjectShape $shape A data class is declared for an object schema. */
        $shape = $node->object;
        $body = '';

        foreach ($shape->required as $name) {
            $body .= $values->presence($name, '$data', '$pointer', false);
        }

        $body .= $values->requirements($node, '$data', '$pointer', false, $shape->required);
        $present = array_fill_keys($shape->required, true);

        foreach ($node->discriminators as $discriminator) {
            if ($discriminator->requirement !== null) {
                $present[$discriminator->discriminator->property] = true;
            }
        }

        $arguments = [];

        foreach ($properties as $name => $property) {
            $key = ValueRenderer::literal($name);
            $child = SchemaUse::fromConstraints($shape->properties[$name], $use->direction, $use->inline);
            $expression = $values->hydrate($child, "\$data[{$key}]", ValueRenderer::pointer('$pointer', $name));

            if (! isset($present[$name])) {
                $expression = "array_key_exists({$key}, \$data) ? {$expression} : null";
            }

            $arguments[] = "    {$property}: {$expression},";
        }

        if ($bag !== null) {
            $keys = ValueRenderer::literal(array_fill_keys([...array_keys($shape->properties), ...$shape->excluded], true), 4);
            // @phpstan-ignore argument.type (an object that forbids additional properties gets a class, so a map never does)
            $child = SchemaUse::fromConstraints($shape->additionalProperties, $use->direction, $use->inline);
            $conversion = $values->hydrate($child, '$value', '$itemPointer');
            $body .= "\$additional = [];\n\nforeach (\$data as \$key => \$value) {\n    if (isset({$keys}[\$key])) {\n        continue;\n    }\n\n"
                . "    \$itemPointer = \$pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) \$key);\n"
                . "    \$additional[\$key] = {$conversion};\n}\n\n";
            $arguments[] = "    {$bag}: \$additional,";
        }

        return $body . ($arguments === [] ? 'return new self();' : "return new self(\n" . implode("\n", $arguments) . "\n);");
    }

    /**
     * Serialize constructor values while preserving absence and literal object member names.
     *
     * @param array<array-key, string> $properties
     */
    private function serialize(SchemaNode $node, array $properties, ?string $bag, ValueRenderer $values, PhpNamespace $namespace): string
    {
        $use = $node->composition->use;
        /** @var ObjectShape $shape A data class is declared for an object schema. */
        $shape = $node->object;
        $body = '$data = [];' . "\n\n";
        $serializedProperties = [];

        foreach ($properties as $name => $property) {
            $key = ValueRenderer::literal($name);
            $child = SchemaUse::fromConstraints($shape->properties[$name], $use->direction, $use->inline);
            $serializedProperties[$name] = $child;
            $conversion = $values->serializeProperty($child, '$this->' . $property, ValueRenderer::pointer('$pointer', $name));
            $statement = "\$data[{$key}] = {$conversion};";

            if (in_array((string) $name, $shape->required, true)) {
                $body .= $statement . "\n";
            } else {
                $namespace->addUse(Optional::class);
                $body = rtrim($body) . "\n\n" . 'if (! $this->' . $property . ' instanceof ' . $namespace->simplifyName(Optional::class) . ") {\n    {$statement}\n}\n\n";
            }
        }

        if ($bag !== null) {
            $namespace->addUse(InvalidArgumentException::class);
            $exception = $namespace->simplifyName(InvalidArgumentException::class);
            $keys = ValueRenderer::literal(array_fill_keys([...array_keys($shape->properties), ...$shape->excluded], true), 4);
            // @phpstan-ignore argument.type (an object that forbids additional properties gets a class, so a map never does)
            $child = SchemaUse::fromConstraints($shape->additionalProperties, $use->direction, $use->inline);
            $conversion = $values->serialize($child, '$value', '$itemPointer');
            $body = rtrim($body) . "\n\nforeach (\$this->{$bag} as \$key => \$value) {\n"
                . "    \$itemPointer = \$pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) \$key);\n\n"
                . "    if (isset({$keys}[\$key])) {\n        throw new {$exception}('Additional property collides with a declared or excluded field at [' . \$itemPointer . '].');\n    }\n\n"
                . "    \$data[\$key] = {$conversion};\n}\n\n";
        }

        foreach (array_diff($shape->required, array_map(strval(...), array_keys($shape->properties))) as $name) {
            $body .= $values->presence($name, '$data', '$pointer', true);
        }

        return $body . $values->requirements($node, '$data', '$pointer', true, $shape->required, $serializedProperties) . 'return (object) $data;';
    }
}
