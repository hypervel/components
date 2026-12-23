<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use DateTimeInterface;
use Hypervel\Head\SchemaType;

#[SchemaType('ProfilePage')]
class ProfilePage extends WebPage
{
    /**
     * Set the person or organization the profile belongs to.
     */
    public function mainEntity(Person|Organization|SchemaReference $entity): static
    {
        return $this->set('mainEntity', $entity);
    }

    /**
     * Set the date the profile was created.
     */
    public function createdAt(DateTimeInterface|string $date): static
    {
        return $this->date('dateCreated', $date);
    }

    /**
     * Set the modification date.
     */
    public function modifiedAt(DateTimeInterface|string $date): static
    {
        return $this->date('dateModified', $date);
    }
}
