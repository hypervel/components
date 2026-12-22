<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Types\ModelProperty;

use Hypervel\Database\Eloquent\Model;
use Hypervel\PHPStan\Properties\ModelPropertyHelper;
use PHPStan\Analyser\NameScope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ErrorType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;

#[AutowiredService]
class ModelPropertyTypeNodeResolverExtension implements TypeNodeResolverExtension
{
    /**
     * Create a new model property type node resolver extension instance.
     */
    public function __construct(
        private TypeNodeResolver $baseResolver,
        #[AutowiredParameter(ref: '%checkModelProperties%')]
        private bool $active,
        private ModelPropertyHelper $modelPropertyHelper,
        private ReflectionProvider $reflectionProvider,
    ) {
    }

    /**
     * Resolve a model property name or attribute map key.
     */
    public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
    {
        if (! $typeNode instanceof GenericTypeNode) {
            return null;
        }

        $name = (string) $typeNode->type;
        $key = $name === 'model-property-key';

        if (! $key && $name !== 'model-property') {
            return null;
        }

        if (! $this->active) {
            return $key ? TypeCombinator::union(new IntegerType, new StringType) : new StringType;
        }

        if (count($typeNode->genericTypes) !== 1) {
            return new ErrorType;
        }

        $genericType = $this->baseResolver->resolve($typeNode->genericTypes[0], $nameScope);

        if ((new ObjectType(Model::class))->isSuperTypeOf($genericType)->no()) {
            return new ErrorType;
        }

        if ($genericType instanceof NeverType) {
            return new ErrorType;
        }

        // A file calling a method with such a parameter does not have to use a model itself
        $className = $nameScope->getClassName();

        if ($className !== null && $this->reflectionProvider->hasClass($className)) {
            $this->modelPropertyHelper->trackSchemaDependency($this->reflectionProvider->getClass($className));
        }

        $property = new GenericModelPropertyType($genericType, $this->modelPropertyHelper);

        return $key
            ? TypeCombinator::union($property, new GenericModelPropertyIntegerType($genericType, $this->modelPropertyHelper))
            : $property;
    }
}
