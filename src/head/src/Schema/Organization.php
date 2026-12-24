<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\Schema\Concerns\HasSameAs;
use Hypervel\Head\SchemaType;

#[SchemaType('Organization')]
class Organization extends SchemaObject
{
    use HasSameAs;

    /**
     * Set the organization name.
     */
    public function name(string $name): static
    {
        return $this->set('name', $name);
    }

    /**
     * Set the organization URL.
     */
    public function url(string $url): static
    {
        return $this->set('url', $url);
    }

    /**
     * Set the organization logo.
     */
    public function logo(string|ImageObject|SchemaReference $logo): static
    {
        return $this->set('logo', $logo);
    }
}
