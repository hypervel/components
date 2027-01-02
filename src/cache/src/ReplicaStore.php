<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;

/** @internal */
final readonly class ReplicaStore
{
    /**
     * @param Closure(string): mixed $get
     * @param Closure(list<string>): array<array-key, mixed> $many
     */
    public function __construct(
        private Closure $get,
        private Closure $many,
    ) {
    }

    public function get(string $key): mixed
    {
        return ($this->get)($key);
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    public function many(array $keys): array
    {
        return ($this->many)($keys);
    }
}
