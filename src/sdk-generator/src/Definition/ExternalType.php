<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use ReflectionClass;
use ReflectionException;

use function array_unique;
use function array_values;
use function sort;

class ExternalType
{
    /** @var list<string> */
    private array $packages = [];

    private ?string $hydratorClass = null;

    private ?string $hydratorMethod = null;

    private ?string $serializerClass = null;

    private ?string $serializerMethod = null;

    /**
     * Start an external class or interface mapping.
     */
    private function __construct(private readonly string $class)
    {
    }

    /**
     * Use the given PHP class or interface for a wire value.
     */
    public static function make(string $class): self
    {
        return new self($class);
    }

    /**
     * Declare the direct Composer packages used by this mapping.
     */
    public function providedBy(string ...$packages): static
    {
        $this->packages = [...$this->packages, ...array_values($packages)];

        return $this;
    }

    /**
     * Hydrate through a static factory receiving one wire value.
     */
    public function hydrateUsing(string $class, string $method): static
    {
        $this->hydratorClass = $class;
        $this->hydratorMethod = $method;

        return $this;
    }

    /**
     * Serialize through an instance method or a static class and method pair.
     */
    public function serializeUsing(string $classOrMethod, ?string $method = null): static
    {
        $this->serializerClass = $method === null ? null : $classOrMethod;
        $this->serializerMethod = $method ?? $classOrMethod;

        return $this;
    }

    /**
     * Validate callable shapes and component dependencies without invoking them.
     */
    public function freeze(PackageLayout $package): ExternalTypeMapping
    {
        $definition = $package->definition;
        if ($this->hydratorClass === null || $this->hydratorMethod === null || $this->serializerMethod === null) {
            throw new InvalidDefinitionException("External type [{$this->class}] in [{$definition}] requires both hydration and serialization methods.");
        }

        try {
            // @phpstan-ignore argument.type (reflection checks the name and the failure is caught)
            $type = new ReflectionClass($this->class);
        } catch (ReflectionException $exception) {
            throw new InvalidDefinitionException("Cannot resolve external type [{$this->class}] in [{$definition}].", previous: $exception);
        }

        if ($type->isTrait()) {
            throw new InvalidDefinitionException("External type [{$this->class}] in [{$definition}] must be a class or interface, not a trait.");
        }

        $hydrator = ExternalMethod::resolve($this->hydratorClass, $this->hydratorMethod, true, 1, $definition);
        $staticSerializer = $this->serializerClass !== null;
        $serializer = ExternalMethod::resolve($this->serializerClass ?? $type->getName(), $this->serializerMethod, $staticSerializer, $staticSerializer ? 1 : 0, $definition);

        if (! $hydrator->canReturnObject()) {
            throw new InvalidDefinitionException("Hydrator [{$hydrator->class}::{$hydrator->name}] in [{$definition}] cannot return the mapped object type.");
        }

        if ($staticSerializer && ! $serializer->acceptsObject($type->getName())) {
            throw new InvalidDefinitionException("Serializer [{$serializer->class}::{$serializer->name}] in [{$definition}] does not accept [{$type->getName()}].");
        }

        $packages = array_values(array_unique($this->packages));
        sort($packages, SORT_STRING);

        $package->ensureRequirements(...$packages);

        if ($packages === []) {
            foreach (array_unique([$type->getName(), $hydrator->class, $serializer->class]) as $class) {
                $reflection = new ReflectionClass($class);

                if ($reflection->isInternal()) {
                    continue;
                }

                $package->ensureHandwrittenClass($reflection);
            }
        }

        return new ExternalTypeMapping($type->getName(), $hydrator, $serializer, $staticSerializer, $packages);
    }
}
