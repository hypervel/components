<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\SchemaType;

#[SchemaType('SoftwareApplication')]
class SoftwareApplication extends SchemaObject
{
    /**
     * Set the aggregate rating.
     *
     * Google requires a rating or review before it shows a software app rich result.
     */
    public function aggregateRating(AggregateRating $rating): static
    {
        return $this->set('aggregateRating', $rating);
    }

    /**
     * Set the application category.
     */
    public function applicationCategory(string $category): static
    {
        return $this->set('applicationCategory', $category);
    }

    /**
     * Set the application description.
     */
    public function description(string $description): static
    {
        return $this->set('description', $description);
    }

    /**
     * Set the application images.
     *
     * @param array<int, ImageObject|SchemaReference|string>|ImageObject|SchemaReference|string $image
     */
    public function image(string|ImageObject|SchemaReference|array $image): static
    {
        return $this->set('image', $image);
    }

    /**
     * Set the application name.
     */
    public function name(string $name): static
    {
        return $this->set('name', $name);
    }

    /**
     * Set the application offers.
     *
     * @param array<int, Offer>|Offer $offers
     */
    public function offers(Offer|array $offers): static
    {
        return $this->set('offers', $offers);
    }

    /**
     * Set the supported operating systems.
     */
    public function operatingSystem(string $operatingSystem): static
    {
        return $this->set('operatingSystem', $operatingSystem);
    }

    /**
     * Set the application URL.
     */
    public function url(string $url): static
    {
        return $this->set('url', $url);
    }
}
