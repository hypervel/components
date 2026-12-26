<?php

declare(strict_types=1);

namespace Hypervel\Hashing;

use Hypervel\Contracts\Hashing\Hasher;
use SensitiveParameter;

use function is_null;
use function password_get_info;
use function password_verify;

abstract class AbstractHasher implements Hasher
{
    /**
     * Get information about the given hashed value.
     */
    public function info(string $hashedValue): array
    {
        return password_get_info($hashedValue);
    }

    /**
     * Check the given plain value against a hash.
     */
    public function check(#[SensitiveParameter] string $value, ?string $hashedValue, array $options = []): bool
    {
        if (! $this->hasHash($hashedValue)) {
            return false;
        }

        return password_verify($value, $hashedValue);
    }

    /**
     * Determine whether a hash value is present.
     *
     * @phpstan-assert-if-true non-empty-string $hashedValue
     */
    protected function hasHash(?string $hashedValue): bool
    {
        return ! is_null($hashedValue) && $hashedValue !== '';
    }
}
