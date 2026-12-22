<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Concerns;

use Hypervel\PHPStan\Properties\ModelPropertyHelper;
use PHPStan\Type\Generic\TemplateTypeReference;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

trait HasModelPropertyType
{
    /**
     * Create a new generic model property type instance.
     */
    public function __construct(private Type $type, private ModelPropertyHelper $modelPropertyHelper)
    {
        parent::__construct();
    }

    /**
     * Describe the type.
     */
    public function describe(VerbosityLevel $level): string
    {
        return 'model property of ' . $this->type->describe($level);
    }

    /**
     * Get the classes the type refers to.
     *
     * @return string[]
     */
    public function getReferencedClasses(): array
    {
        return $this->getGenericType()->getReferencedClasses();
    }

    /**
     * Get the model whose properties this type names.
     */
    public function getGenericType(): Type
    {
        return $this->type;
    }

    /**
     * Determine whether the type equals another.
     */
    public function equals(Type $type): bool
    {
        return $type instanceof self && $this->type->equals($type->type);
    }

    /**
     * Map the model type through a callback.
     */
    public function traverse(callable $cb): Type
    {
        $newType = $cb($this->getGenericType());

        if ($newType === $this->getGenericType()) {
            return $this;
        }

        return new self($newType, $this->modelPropertyHelper);
    }

    /**
     * Get the template types the model type refers to.
     *
     * @return TemplateTypeReference[]
     */
    public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
    {
        $variance = $positionVariance->compose(TemplateTypeVariance::createCovariant());

        return $this->getGenericType()->getReferencedTemplateTypes($variance);
    }

    /**
     * Determine whether the type has template or late-resolvable parts.
     */
    public function hasTemplateOrLateResolvableType(): bool
    {
        return true;
    }

    /**
     * Restore the type from var_export() output.
     *
     * @param mixed[] $properties
     */
    public static function __set_state(array $properties): Type
    {
        return new self($properties['type'], $properties['modelPropertyHelper']);
    }
}
