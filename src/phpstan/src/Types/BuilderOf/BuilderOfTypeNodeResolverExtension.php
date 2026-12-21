<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Types\BuilderOf;

use Hypervel\Database\Eloquent\Model;
use Hypervel\PHPStan\Methods\BuilderHelper;
use Hypervel\PHPStan\Support\RuntimeInputs;
use PHPStan\Analyser\NameScope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverAwareExtension;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

use function count;
use function in_array;

#[AutowiredService]
class BuilderOfTypeNodeResolverExtension implements TypeNodeResolverExtension, TypeNodeResolverAwareExtension
{
    private TypeNodeResolver $typeNodeResolver;

    /**
     * Create the builder-of type node resolver.
     */
    public function __construct(
        private BuilderHelper $builderHelper,
        private ReflectionProvider $reflectionProvider,
        private RuntimeInputs $runtimeInputs,
    ) {
    }

    /**
     * Resolve a builder-of, model-query-of or morph-query-of type node.
     */
    public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
    {
        if (! $typeNode instanceof GenericTypeNode) {
            return null;
        }

        $typeName = (string) $typeNode->type;

        if ($typeName === 'morph-query-of') {
            if (count($typeNode->genericTypes) !== 2) {
                return null;
            }

            $targetType = $this->typeNodeResolver->resolve($typeNode->genericTypes[0], $nameScope);
            $fallbackType = $this->typeNodeResolver->resolve($typeNode->genericTypes[1], $nameScope);

            if ($targetType instanceof NeverType || $targetType->isString()->no() || $fallbackType instanceof NeverType) {
                return null;
            }

            // A morph query type reads the booted morph map, so the declaring class depends on runtime inputs.
            $className = $nameScope->getClassName();

            if ($className !== null && $this->reflectionProvider->hasClass($className)) {
                $this->runtimeInputs->track($this->reflectionProvider->getClass($className));
            }

            return new MorphQueryOfType($targetType, $fallbackType, $this->builderHelper);
        }

        if (! in_array($typeName, ['builder-of', 'model-query-of'], true)) {
            return null;
        }

        if (count($typeNode->genericTypes) < 1 || count($typeNode->genericTypes) > 2) {
            return null;
        }

        $genericType = $this->typeNodeResolver->resolve($typeNode->genericTypes[0], $nameScope);

        if ($genericType instanceof NeverType || (new ObjectType(Model::class))->isSuperTypeOf($genericType)->no()) {
            return null;
        }

        $relationType = isset($typeNode->genericTypes[1])
            ? $this->typeNodeResolver->resolve($typeNode->genericTypes[1], $nameScope)
            : null;

        if ($relationType !== null && (! $relationType->isString()->yes() || $relationType instanceof NeverType)) {
            return null;
        }

        return new BuilderOfType($genericType, $this->builderHelper, $relationType, $typeName === 'model-query-of');
    }

    /**
     * Set the resolver used for the inner type nodes.
     */
    public function setTypeNodeResolver(TypeNodeResolver $typeNodeResolver): void
    {
        $this->typeNodeResolver = $typeNodeResolver;
    }
}
