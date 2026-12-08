<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Hashing;

use SensitiveParameter;

interface Hasher
{
    /**
     * Get information about the given hashed value.
     *
     * @return array{algo: null|string, algoName: string, options: array<string, mixed>}
     */
    public function info(string $hashedValue): array;

    /**
     * Hash the given value.
     *
     * @param array<string, mixed> $options
     */
    public function make(#[SensitiveParameter] string $value, array $options = []): string;

    /**
     * Check the given plain value against a hash.
     *
     * @param array<string, mixed> $options
     */
    public function check(#[SensitiveParameter] string $value, ?string $hashedValue, array $options = []): bool;

    /**
     * Check if the given hash has been hashed using the given options.
     *
     * @param array<string, mixed> $options
     */
    public function needsRehash(?string $hashedValue, array $options = []): bool;
}
