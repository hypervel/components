<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\SchemaType;

#[SchemaType('AggregateRating')]
class AggregateRating extends SchemaObject
{
    /**
     * Set the average rating.
     */
    public function ratingValue(float|int|string $value): static
    {
        return $this->set('ratingValue', $value);
    }

    /**
     * Set the number of ratings.
     */
    public function ratingCount(int $count): static
    {
        return $this->set('ratingCount', $count);
    }

    /**
     * Set the number of reviews.
     */
    public function reviewCount(int $count): static
    {
        return $this->set('reviewCount', $count);
    }

    /**
     * Set the highest possible rating.
     */
    public function bestRating(float|int|string $rating): static
    {
        return $this->set('bestRating', $rating);
    }

    /**
     * Set the lowest possible rating.
     */
    public function worstRating(float|int|string $rating): static
    {
        return $this->set('worstRating', $rating);
    }
}
