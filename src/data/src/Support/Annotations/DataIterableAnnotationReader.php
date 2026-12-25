<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Annotations;

use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Traversable;

use function array_push;
use function ltrim;

class DataIterableAnnotationReader
{
    protected ?Lexer $lexer = null;

    protected ?PhpDocParser $parser = null;

    /**
     * Get iterable annotations declared for class properties.
     *
     * @param ReflectionClass<object> $class
     * @return array<string, non-empty-list<DataIterableAnnotation>>
     */
    public function getForClass(ReflectionClass $class): array
    {
        $node = $this->parse($class->getDocComment());

        if ($node === null) {
            return [];
        }

        $annotations = [];

        foreach ($node->getPropertyTagValues() as $tag) {
            $property = ltrim($tag->propertyName, '$');
            $resolved = $this->extract($tag->type, $class->getName(), $property);

            if ($resolved !== []) {
                $annotations[$property] = $resolved;
            }
        }

        return $annotations;
    }

    /**
     * Get the item type a collection class declares for its parent, such as `@extends Collection<int, SongData>`.
     *
     * @param ReflectionClass<object> $class
     */
    public function getForCollectionClass(ReflectionClass $class): ?DataIterableAnnotation
    {
        // Only an iterable class describes its items; an interface's @extends tags name parent interfaces.
        $node = $class->isInterface() || ! $class->implementsInterface(Traversable::class)
            ? null
            : $this->parse($class->getDocComment());
        $extends = $node?->getExtendsTagValues()[0] ?? null;

        if ($node === null || $extends === null || $extends->type->genericTypes === []) {
            return null;
        }

        $genericTypes = $extends->type->genericTypes;
        $itemType = $genericTypes[1] ?? $genericTypes[0];

        // A template item, such as `TData of SongData`, is read as its bound; an unbounded one has no item type.
        if ($itemType instanceof IdentifierTypeNode) {
            foreach ($node->getTags() as $tag) {
                if ($tag->value instanceof TemplateTagValueNode && $tag->value->name === $itemType->name) {
                    $itemType = $tag->value->bound;

                    break;
                }
            }
        }

        return $itemType === null ? null : new DataIterableAnnotation(
            containerType: (string) $extends->type->type,
            itemType: $itemType,
            declaringClass: $class->getName(),
        );
    }

    /**
     * Get iterable annotations declared for a property.
     *
     * @return list<DataIterableAnnotation>
     */
    public function getForProperty(ReflectionProperty $property): array
    {
        $node = $this->parse($property->getDocComment());
        $tag = $node?->getVarTagValues()[0] ?? null;

        return $tag === null
            ? []
            : $this->extract($tag->type, $property->getDeclaringClass()->getName());
    }

    /**
     * Get iterable annotations declared for method parameters.
     *
     * @return array<string, non-empty-list<DataIterableAnnotation>>
     */
    public function getForMethod(ReflectionMethod $method): array
    {
        $node = $this->parse($method->getDocComment());

        if ($node === null) {
            return [];
        }

        $annotations = [];

        foreach ($node->getParamTagValues() as $tag) {
            $parameter = ltrim($tag->parameterName, '$');
            $resolved = $this->extract(
                $tag->type,
                $method->getDeclaringClass()->getName(),
                $parameter,
            );

            if ($resolved !== []) {
                $annotations[$parameter] = $resolved;
            }
        }

        return $annotations;
    }

    /**
     * Parse a PHPDoc comment.
     */
    protected function parse(string|false $comment): ?PhpDocNode
    {
        if ($comment === false) {
            return null;
        }

        if ($this->lexer === null || $this->parser === null) {
            $config = new ParserConfig(usedAttributes: []);
            $constantExpressionParser = new ConstExprParser($config);

            $this->lexer = new Lexer($config);
            $this->parser = new PhpDocParser(
                $config,
                new TypeParser($config, $constantExpressionParser),
                $constantExpressionParser,
            );
        }

        return $this->parser->parse(new TokenIterator($this->lexer->tokenize($comment)));
    }

    /**
     * Extract every iterable declaration from a type node.
     *
     * @param class-string $declaringClass
     * @return list<DataIterableAnnotation>
     */
    protected function extract(
        TypeNode $type,
        string $declaringClass,
        ?string $property = null,
    ): array {
        if ($type instanceof NullableTypeNode) {
            return $this->extract($type->type, $declaringClass, $property);
        }

        if ($type instanceof UnionTypeNode) {
            $annotations = [];

            foreach ($type->types as $subType) {
                array_push($annotations, ...$this->extract($subType, $declaringClass, $property));
            }

            return $annotations;
        }

        if ($type instanceof ArrayTypeNode) {
            return [new DataIterableAnnotation(
                containerType: 'array',
                itemType: $type->type,
                declaringClass: $declaringClass,
                property: $property,
            )];
        }

        if (! $type instanceof GenericTypeNode) {
            return [];
        }

        $container = (string) $type->type;
        $genericTypes = $type->genericTypes;

        if ($genericTypes === []) {
            return [];
        }

        if ($container === 'list' || $container === 'non-empty-list') {
            return [new DataIterableAnnotation(
                containerType: 'array',
                itemType: $genericTypes[0],
                declaringClass: $declaringClass,
                property: $property,
            )];
        }

        return [new DataIterableAnnotation(
            containerType: $container,
            itemType: $genericTypes[1] ?? $genericTypes[0],
            declaringClass: $declaringClass,
            property: $property,
        )];
    }
}
