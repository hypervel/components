<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Hypervel\Database\Eloquent\Attributes\UseFactory;
use LogicException;
use ReflectionClass;
use ReflectionProperty;

use function is_array;
use function is_callable;
use function is_numeric;
use function property_exists;

/**
 * @template TFactory of Factory
 */
trait HasFactory
{
    /**
     * Get a new factory instance for the model.
     *
     * @param null|array<string, mixed>|(callable(array<string, mixed>, null|static): array<string, mixed>)|int $count
     * @param array<string, mixed>|(callable(array<string, mixed>, null|static): array<string, mixed>) $state
     * @return TFactory
     */
    public static function factory(callable|array|int|null $count = null, callable|array $state = []): Factory
    {
        $factory = static::newFactory() ?? Factory::factoryForModel(static::class);

        return $factory
            ->count(is_numeric($count) ? $count : null)
            ->state(is_callable($count) || is_array($count) ? $count : $state);
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return null|TFactory
     */
    protected static function newFactory(): ?Factory
    {
        if (property_exists(static::class, 'factory') && ($property = new ReflectionProperty(static::class, 'factory'))->isStatic()) {
            throw new LogicException("The \$factory property on [{$property->class}] is not supported in Hypervel. Use #[UseFactory] or override newFactory() instead.");
        }

        return static::getUseFactoryAttribute();
    }

    /**
     * Get the factory from the UseFactory class attribute.
     *
     * @return null|TFactory
     */
    protected static function getUseFactoryAttribute(): ?Factory
    {
        $attributes = (new ReflectionClass(static::class))
            ->getAttributes(UseFactory::class);

        if ($attributes !== []) {
            $useFactory = $attributes[0]->newInstance();

            /** @var TFactory $factory */
            $factory = $useFactory->factoryClass::new();

            return $factory->useModel(static::class);
        }

        return null;
    }
}
