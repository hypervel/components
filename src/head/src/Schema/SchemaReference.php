<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<array{'@id': string}>
 */
class SchemaReference implements Arrayable, JsonSerializable
{
    /**
     * Create a reference to a schema node.
     */
    public function __construct(protected string $id)
    {
    }

    /**
     * Get the reference as an array.
     *
     * @return array{'@id': string}
     */
    public function toArray(): array
    {
        return ['@id' => $this->id];
    }

    /**
     * Get the reference's JSON representation.
     *
     * @return array{'@id': string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
