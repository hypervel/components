<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Model;
use ReflectionClass;

use function is_array;
use function is_callable;
use function is_numeric;

/**
 * @template TFactory of Factory
 */
trait HasFactory
{
    /**
     * Get a new factory instance for the model.
     *
     * @template TParent of Model|null
     *
     * @param null|array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>)|int $count
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $state
     * @return TFactory
     */
    public static function factory(callable|array|int|null $count = null, callable|array $state = []): Factory
    {
        $factory = static::newFactory() ?? Factory::factoryForModel(static::class);

        // @phpstan-ignore return.type (The fallback looks up the concrete factory by model name.)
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
        // @phpstan-ignore staticProperty.notFound (models may define the optional $factory property), property.staticAccess (virtual DB columns or unknown schemas appear as instance properties)
        if (isset(static::$factory)) {
            return static::$factory::new();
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
