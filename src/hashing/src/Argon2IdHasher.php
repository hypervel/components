<?php

declare(strict_types=1);

namespace Hypervel\Hashing;

use RuntimeException;
use SensitiveParameter;

use function password_verify;

class Argon2IdHasher extends ArgonHasher
{
    /**
     * Check the given plain value against a hash.
     *
     * @throws RuntimeException
     */
    public function check(#[SensitiveParameter] string $value, ?string $hashedValue, array $options = []): bool
    {
        if (! $this->hasHash($hashedValue)) {
            return false;
        }

        if ($this->verifyAlgorithm && ! $this->isUsingCorrectAlgorithm($hashedValue)) {
            throw new RuntimeException('This password does not use the Argon2id algorithm.');
        }

        return password_verify($value, $hashedValue);
    }

    /**
     * Get the algorithm that should be used for hashing.
     */
    protected function algorithm(): int|string
    {
        return PASSWORD_ARGON2ID;
    }

    /**
     * Verify the hashed value's algorithm.
     */
    protected function isUsingCorrectAlgorithm(string $hashedValue): bool
    {
        return $this->info($hashedValue)['algoName'] === 'argon2id';
    }
}
