<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

/** A single store visible to every process that shares signals and locks. */
interface CoordinationStore extends Store, LockProvider
{
    /** Atomically insert a timed marker unless a live entry already exists. */
    public function add(string $key, mixed $value, int $seconds): bool;
}
