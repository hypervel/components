<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\SchemaType;

#[SchemaType('ImageObject')]
class ImageObject extends SchemaObject
{
    /**
     * Set the image URL.
     */
    public function url(string $url): static
    {
        return $this->set('url', $url);
    }

    /**
     * Set the image width.
     */
    public function width(int|string $width): static
    {
        return $this->set('width', $width);
    }

    /**
     * Set the image height.
     */
    public function height(int|string $height): static
    {
        return $this->set('height', $height);
    }
}
