<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Contracts;

use SensitiveParameter;

interface ManagerContract
{
    /**
     * Encode a payload into a token.
     *
     * @param array<string, mixed> $payload
     */
    public function encode(array $payload): string;

    /**
     * Decode a token into its payload.
     *
     * @return array<string, mixed>
     */
    public function decode(#[SensitiveParameter] string $token, bool $validate = true, bool $checkBlacklist = true): array;

    /**
     * Refresh a token.
     *
     * @param array<string, mixed> $customClaims
     */
    public function refresh(
        #[SensitiveParameter]
        string $token,
        bool $forceForever = false,
        bool $resetClaims = false,
        array $customClaims = [],
        int|false|null $ttl = false,
    ): string;

    /**
     * Invalidate a token.
     */
    public function invalidate(#[SensitiveParameter] string $token, bool $forceForever = false): bool;

    /**
     * Determine if the blacklist is enabled.
     */
    public function hasBlacklistEnabled(): bool;
}
