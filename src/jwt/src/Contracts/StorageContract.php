<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Contracts;

interface StorageContract
{
    /**
     * Insert only when absent. Return true for an inserted or confirmed revocation.
     *
     * @param null|positive-int $seconds null keeps the revocation indefinitely
     */
    public function add(string $key, mixed $value, ?int $seconds): bool;

    /**
     * Replace any grace period with an immediate permanent revocation.
     */
    public function forever(string $key, mixed $value): bool;

    /**
     * Retrieve an item from storage.
     */
    public function get(string $key): mixed;

    /**
     * Remove an item from storage.
     */
    public function destroy(string $key): void;

    /**
     * Remove all items from storage.
     */
    public function flush(): void;
}
