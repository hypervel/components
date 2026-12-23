<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\Schema\Concerns\HasSameAs;
use Hypervel\Head\SchemaType;

#[SchemaType('Person')]
class Person extends SchemaObject
{
    use HasSameAs;

    /**
     * Set the person's name.
     */
    public function name(string $name): static
    {
        return $this->set('name', $name);
    }

    /**
     * Set the person's URL.
     */
    public function url(string $url): static
    {
        return $this->set('url', $url);
    }

    /**
     * Set the person's images.
     *
     * @param array<int, ImageObject|SchemaReference|string>|ImageObject|SchemaReference|string $image
     */
    public function image(string|ImageObject|SchemaReference|array $image): static
    {
        return $this->set('image', $image);
    }

    /**
     * Set the person's identifier.
     *
     * @param SchemaObject|string $identifier an identifier value, or a PropertyValue schema object naming its scheme
     */
    public function identifier(string|SchemaObject $identifier): static
    {
        return $this->set('identifier', $identifier);
    }
}
