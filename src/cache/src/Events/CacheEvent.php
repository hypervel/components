<?php

declare(strict_types=1);

namespace Hypervel\Cache\Events;

use UnitEnum;

use function Hypervel\Support\enum_value;

abstract class CacheEvent
{
    /**
     * The name of the cache store.
     */
    public ?string $storeName;

    /**
     * The key of the event.
     */
    public string $key;

    /**
     * The tags that were assigned to the key.
     *
     * @var array<int, string>
     */
    public array $tags;

    /**
     * Create a new event instance.
     *
     * @param array<int, string> $tags
     */
    public function __construct(?string $storeName, UnitEnum|string $key, array $tags = [])
    {
        $this->storeName = $storeName;
        $this->key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $this->tags = $tags;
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
