<?php

declare(strict_types=1);

namespace Hypervel\Cache\Events;

class CacheFlushed
{
    /**
     * Create a new event instance.
     *
     * @param array<int, string> $tags
     */
    public function __construct(
        public ?string $storeName,
        public array $tags = [],
    ) {
    }

    /**
     * Set the tags for the cache event.
     *
     * @param array<int, string> $tags
     * @return $this
     */
    public function setTags(array $tags): static
    {
        $this->tags = $tags;

        return $this;
    }
}
