<?php

declare(strict_types=1);

namespace Hypervel\Cache\Events;

use SensitiveParameter;
use UnitEnum;

class CacheHit extends CacheEvent
{
    /**
     * The value that was retrieved.
     */
    public mixed $value;

    /**
     * Create a new event instance.
     *
     * @param array<int, string> $tags
     */
    public function __construct(?string $storeName, UnitEnum|string $key, #[SensitiveParameter] mixed $value, array $tags = [])
    {
        parent::__construct($storeName, $key, $tags);

        $this->value = $value;
    }
}
