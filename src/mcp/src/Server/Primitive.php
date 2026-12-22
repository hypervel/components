<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server;

use Hypervel\Container\Container;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Mcp\Schema\Icon;
use Hypervel\Mcp\Server\Concerns\HasIcons;
use Hypervel\Mcp\Server\Concerns\HasMeta;
use Hypervel\Support\Str;

use function array_map;
use function method_exists;

/**
 * @implements Arrayable<array<string, mixed>>
 */
abstract class Primitive implements Arrayable
{
    use HasIcons;
    use HasMeta;

    /**
     * The primitive properties that replace Laravel's configuration attributes.
     */
    protected const array UNSUPPORTED_ATTRIBUTES = [
        'Hypervel\Mcp\Server\Attributes\Name' => '$name property',
        'Hypervel\Mcp\Server\Attributes\Title' => '$title property',
        'Hypervel\Mcp\Server\Attributes\Description' => '$description property',
    ];

    protected string $name = '';

    protected string $title = '';

    protected string $description = '';

    /**
     * Get the primitive name.
     */
    public function name(): string
    {
        self::ensureSupportedAttributes(static::UNSUPPORTED_ATTRIBUTES);

        return $this->name !== '' ? $this->name : Str::kebab(class_basename($this));
    }

    /**
     * Get the primitive title.
     */
    public function title(): string
    {
        self::ensureSupportedAttributes(static::UNSUPPORTED_ATTRIBUTES);

        return $this->title !== '' ? $this->title : Str::headline(class_basename($this));
    }

    /**
     * Get the primitive description.
     */
    public function description(): string
    {
        self::ensureSupportedAttributes(static::UNSUPPORTED_ATTRIBUTES);

        return $this->description !== '' ? $this->description : Str::headline(class_basename($this));
    }

    /**
     * Get the primitive metadata.
     *
     * @return null|array<string, mixed>
     */
    public function meta(): ?array
    {
        return $this->meta;
    }

    /**
     * Get the primitive icons.
     *
     * @return list<Icon>
     */
    public function icons(): array
    {
        return [];
    }

    /**
     * Merge the resolved icons into the primitive array.
     *
     * @template T of array<string, mixed>
     *
     * @param T $baseArray
     * @return array{icons?: list<array<string, mixed>>}&T
     */
    protected function mergeIcons(array $baseArray): array
    {
        $icons = $this->resolvedIcons();

        if ($icons === []) {
            return $baseArray;
        }

        return [...$baseArray, 'icons' => array_map(fn (Icon $icon): array => $icon->toArray(), $icons)];
    }

    /**
     * Determine whether the primitive may be registered for this request.
     */
    public function eligibleForRegistration(): bool
    {
        if (method_exists($this, 'shouldRegister')) {
            return Container::getInstance()->call([$this, 'shouldRegister']);
        }

        return true;
    }

    /**
     * Convert the primitive to its method call representation.
     *
     * @return array<string, mixed>
     */
    abstract public function toMethodCall(): array;

    /**
     * Convert the primitive to an array.
     *
     * @return array<string, mixed>
     */
    abstract public function toArray(): array;
}
