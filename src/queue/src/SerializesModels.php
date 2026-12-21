<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Queue\Attributes\WithoutRelations;
use Hypervel\Support\ClassMetadataCache;
use ReflectionProperty;

use function array_key_exists;

trait SerializesModels
{
    use SerializesAndRestoresModelIdentifiers;

    /**
     * Prepare the instance values for serialization.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $values = [];
        $properties = ClassMetadataCache::instanceProperties($this);
        $classLevelWithoutRelations = ClassMetadataCache::hasClassAttribute($this, WithoutRelations::class, ascend: true);

        foreach ($properties as $name => $property) {
            if (! $property->isInitialized($this)) {
                continue;
            }

            $value = $this->getPropertyValue($property);

            if ($property->hasDefaultValue() && $value === $property->getDefaultValue()) {
                continue;
            }

            $values[$name] = $this->getSerializedPropertyValue(
                $value,
                ! $classLevelWithoutRelations && $property->getAttributes(WithoutRelations::class) === []
            );
        }

        return $values;
    }

    /**
     * Restore the model after serialization.
     *
     * @param array<string, mixed> $values
     */
    public function __unserialize(array $values): void
    {
        if ($values === []) {
            return;
        }

        foreach (ClassMetadataCache::instanceProperties($this) as $name => $property) {
            if (! array_key_exists($name, $values)) {
                continue;
            }

            // Unlike Laravel, the stored value is restored without running a set hook, as native
            // unserialization does, since the hook already ran when the value was stored.
            $property->setRawValue(
                $this,
                $this->getRestoredPropertyValue($values[$name])
            );
        }
    }

    /**
     * Get the property value for the given property.
     *
     * Unlike Laravel, this reads the stored value without running a get hook, as native
     * serialization does.
     */
    protected function getPropertyValue(ReflectionProperty $property): mixed
    {
        return $property->getRawValue($this);
    }
}
