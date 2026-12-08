<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Contracts;

interface BlacklistContract
{
    /**
     * Add the token (jti claim) to the blacklist.
     *
     * @param array<string, mixed> $payload
     */
    public function add(array $payload): bool;

    /**
     * Add the token (jti claim) to the blacklist indefinitely.
     *
     * @param array<string, mixed> $payload
     */
    public function addForever(array $payload): bool;

    /**
     * Determine whether the token has been blacklisted.
     *
     * @param array<string, mixed> $payload
     */
    public function has(array $payload): bool;

    /**
     * Remove the token (jti claim) from the blacklist.
     *
     * @param array<string, mixed> $payload
     */
    public function remove(array $payload): bool;

    /**
     * Remove all tokens from the blacklist.
     */
    public function clear(): bool;
}
