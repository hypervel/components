<?php

declare(strict_types=1);

namespace Hypervel\Cache\Events;

use SensitiveParameter;

class WritingManyKeys extends CacheEvent
{
    /**
     * The keys that are being written.
     *
     * @var list<string>
     */
    public array $keys;

    /**
     * The values that are being written.
     *
     * @var array<int, mixed>
     */
    public array $values;

    /**
     * The number of seconds the keys should be valid.
     */
    public ?int $seconds;

    /**
     * Create a new event instance.
     *
     * @param list<string> $keys
     * @param array<int, mixed> $values
     * @param array<int, string> $tags
     */
    public function __construct(?string $storeName, array $keys, #[SensitiveParameter] array $values, ?int $seconds = null, array $tags = [])
    {
        parent::__construct($storeName, $keys[0] ?? '', $tags);

        $this->keys = $keys;
        $this->values = $values;
        $this->seconds = $seconds;
    }
}
