<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Types\BuilderOf;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\PHPStan\Methods\BuilderHelper;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\CompoundType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeReference;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;

use function array_merge;

/**
 * The builder type a polymorphic relationship query passes to its callback, written morph-query-of<TType, TFallback>.
 *
 * QueriesRelationships::hasMorph() maps each target through Relation::getMorphedModel() before instantiating it,
 * so morph aliases take precedence over class names while wildcards and unknown targets fall back to the relation's
 * declared builder.
 */
// @phpstan-ignore phpstanApi.interface (PHPStan's own late-resolvable types are compound, so comparisons resolve them first.)
class MorphQueryOfType implements CompoundType, LateResolvableType
{
    use LateResolvableTypeTrait;

    /**
     * Create a morph-query-of type.
     */
    public function __construct(
        private Type $targetType,
        private Type $fallbackType,
        private BuilderHelper $builderHelper,
    ) {
    }

    /**
     * Resolve the builder type for each morph target using runtime morph-map precedence.
     */
    protected function getResult(): Type
    {
        $results = [];
        $needsFallback = false;

        foreach (TypeUtils::flattenTypes($this->targetType) as $target) {
            $constantStrings = $target->getConstantStrings();

            if ($constantStrings !== []) {
                foreach ($constantStrings as $constantString) {
                    $value = $constantString->getValue();

                    if ($value === '*') {
                        $needsFallback = true;

                        continue;
                    }

                    // Look up the original literal once without normalizing, matching Relation::getMorphedModel($type) ?? $type.
                    $builder = $this->builderForModel(Relation::getMorphedModel($value) ?? $value);

                    if ($builder !== null) {
                        $results[] = $builder;
                    } else {
                        $needsFallback = true;
                    }
                }

                continue;
            }

            if ($target->isClassString()->yes()) {
                foreach (TypeUtils::flattenTypes($target->getClassStringObjectType()) as $modelType) {
                    $classReflections = $modelType->getObjectClassReflections();

                    if ($classReflections === [] || ! (new ObjectType(Model::class))->isSuperTypeOf($modelType)->yes()) {
                        $needsFallback = true;

                        continue;
                    }

                    foreach ($classReflections as $classReflection) {
                        $className = $classReflection->getName();
                        $morphedModel = Relation::getMorphedModel($className);
                        $morphedBuilder = $morphedModel !== null ? $this->builderForModel($morphedModel) : null;

                        if ($morphedBuilder !== null) {
                            $results[] = $morphedBuilder;

                            if ($classReflection->isFinal()) {
                                continue;
                            }
                        }

                        $ownBuilder = $this->builderHelper->determineBuilderClass($className, $modelType, modelQuery: true);

                        if ($ownBuilder !== null) {
                            $results[] = $ownBuilder;
                        } elseif ($morphedBuilder === null) {
                            $needsFallback = true;
                        }
                    }
                }

                continue;
            }

            $needsFallback = true;
        }

        if ($needsFallback || $results === []) {
            $results[] = TypeUtils::resolveLateResolvableTypes($this->fallbackType);
        }

        return TypeCombinator::union(...$results);
    }

    /**
     * Determine whether the type can be resolved, waiting for templates and parameter conditionals.
     */
    public function isResolvable(): bool
    {
        return ! $this->containsUnresolvableType($this->targetType)
            && ! $this->containsUnresolvableType($this->fallbackType);
    }

    /**
     * Get the classes the type refers to.
     *
     * @return list<string>
     */
    public function getReferencedClasses(): array
    {
        return array_merge($this->targetType->getReferencedClasses(), $this->fallbackType->getReferencedClasses());
    }

    /**
     * Get the template types the type refers to.
     *
     * @return list<TemplateTypeReference>
     */
    public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
    {
        $variance = $positionVariance->compose(TemplateTypeVariance::createInvariant());

        return array_merge(
            $this->targetType->getReferencedTemplateTypes($variance),
            $this->fallbackType->getReferencedTemplateTypes($variance),
        );
    }

    /**
     * Determine whether the type equals another.
     */
    public function equals(Type $type): bool
    {
        return $type instanceof self
            && $this->targetType->equals($type->targetType)
            && $this->fallbackType->equals($type->fallbackType);
    }

    /**
     * Describe the type.
     */
    public function describe(VerbosityLevel $level): string
    {
        return 'morph-query-of<' . $this->targetType->describe($level) . ', ' . $this->fallbackType->describe($level) . '>';
    }

    /**
     * Map the inner types.
     *
     * @param callable(Type): Type $cb
     */
    public function traverse(callable $cb): Type
    {
        $targetType = $cb($this->targetType);
        $fallbackType = $cb($this->fallbackType);

        if ($this->targetType === $targetType && $this->fallbackType === $fallbackType) {
            return $this;
        }

        return new self($targetType, $fallbackType, $this->builderHelper);
    }

    /**
     * Map the inner types together with another morph-query-of type's.
     */
    public function traverseSimultaneously(Type $right, callable $cb): Type
    {
        if (! $right instanceof self) {
            return $this;
        }

        $targetType = $cb($this->targetType, $right->targetType);
        $fallbackType = $cb($this->fallbackType, $right->fallbackType);

        if ($this->targetType === $targetType && $this->fallbackType === $fallbackType) {
            return $this;
        }

        return new self($targetType, $fallbackType, $this->builderHelper);
    }

    /**
     * Convert the type to a PHPDoc node.
     */
    public function toPhpDocNode(): TypeNode
    {
        return new GenericTypeNode(
            new IdentifierTypeNode('morph-query-of'),
            [$this->targetType->toPhpDocNode(), $this->fallbackType->toPhpDocNode()],
        );
    }

    /**
     * Generalize the inner types.
     */
    public function generalize(GeneralizePrecision $precision): Type
    {
        return $this->traverse(static fn (Type $type): Type => $type->generalize($precision));
    }

    /**
     * Resolve the model-query builder for a class name when it refers to an Eloquent model.
     */
    private function builderForModel(string $className): ?Type
    {
        $classReflection = (new ObjectType($className))->getClassReflection();

        if ($classReflection === null) {
            return null;
        }

        $canonicalName = $classReflection->getName();

        return $this->builderHelper->determineBuilderClass(
            $canonicalName,
            new ObjectType($canonicalName),
            modelQuery: true,
        );
    }

    /**
     * Determine whether a type still contains unresolved templates or late-resolvable types.
     */
    private function containsUnresolvableType(Type $type): bool
    {
        $unresolvable = false;

        TypeTraverser::map($type, static function (Type $innerType, callable $traverse) use (&$unresolvable): Type {
            if ($unresolvable) {
                return $innerType;
            }

            if ($innerType instanceof TemplateType
                || ($innerType instanceof LateResolvableType && ! $innerType->isResolvable())) {
                $unresolvable = true;

                return $innerType;
            }

            return $traverse($innerType);
        });

        return $unresolvable;
    }
}
