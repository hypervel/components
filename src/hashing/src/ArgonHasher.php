<?php

declare(strict_types=1);

namespace Hypervel\Hashing;

use Error;
use Hypervel\Support\Attributes\BootOnly;
use RuntimeException;
use SensitiveParameter;

use function defined;
use function is_int;
use function password_hash;
use function password_needs_rehash;

class ArgonHasher extends AbstractHasher
{
    /**
     * The default memory cost factor.
     */
    protected int $memory = 1024;

    /**
     * The default time cost factor.
     */
    protected int $time = 2;

    /**
     * The default threads factor.
     */
    protected int $threads = 2;

    /**
     * Indicates whether to perform an algorithm check.
     */
    protected bool $verifyAlgorithm = false;

    /**
     * Create a new hasher instance.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->time = (int) ($options['time'] ?? $this->time);
        $this->memory = (int) ($options['memory'] ?? $this->memory);
        $this->threads = $this->threads($options);
        $this->verifyAlgorithm = (bool) ($options['verify'] ?? $this->verifyAlgorithm);
    }

    /**
     * Hash the given value.
     *
     * @throws RuntimeException
     */
    public function make(#[SensitiveParameter] string $value, array $options = []): string
    {
        try {
            $hash = password_hash($value, $this->algorithm(), [
                'memory_cost' => $this->memory($options),
                'time_cost' => $this->time($options),
                'threads' => $this->threads($options),
            ]);
        } catch (Error) {
            throw new RuntimeException('Argon2 hashing not supported.');
        }

        return $hash;
    }

    /**
     * Get the algorithm that should be used for hashing.
     */
    protected function algorithm(): int|string
    {
        return PASSWORD_ARGON2I;
    }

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
            throw new RuntimeException('This password does not use the Argon2i algorithm.');
        }

        return parent::check($value, $hashedValue, $options);
    }

    /**
     * Check if the given hash has been hashed using the given options.
     */
    public function needsRehash(?string $hashedValue, array $options = []): bool
    {
        if (! $this->hasHash($hashedValue)) {
            return false;
        }

        return password_needs_rehash($hashedValue, $this->algorithm(), [
            'memory_cost' => $this->memory($options),
            'time_cost' => $this->time($options),
            'threads' => $this->threads($options),
        ]);
    }

    /**
     * Verifies that the configuration is less than or equal to what is configured.
     *
     * @internal
     */
    public function verifyConfiguration(string $hashedValue): bool
    {
        return $this->isUsingCorrectAlgorithm($hashedValue) && $this->isUsingValidOptions($hashedValue);
    }

    /**
     * Verify the hashed value's algorithm.
     */
    protected function isUsingCorrectAlgorithm(string $hashedValue): bool
    {
        return $this->info($hashedValue)['algoName'] === 'argon2i';
    }

    /**
     * Verify the hashed value's options.
     */
    protected function isUsingValidOptions(string $hashedValue): bool
    {
        ['options' => $options] = $this->info($hashedValue);

        if (
            ! is_int($options['memory_cost'] ?? null)
            || ! is_int($options['time_cost'] ?? null)
            || ! is_int($options['threads'] ?? null)
        ) {
            return false;
        }

        if (
            $options['memory_cost'] > $this->memory
            || $options['time_cost'] > $this->time
            || $options['threads'] > $this->threads
        ) {
            return false;
        }

        return true;
    }

    /**
     * Set the default password memory factor.
     *
     * Mutates the shared hasher instance held by the HashManager;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setMemory(int $memory): static
    {
        $this->memory = $memory;

        return $this;
    }

    /**
     * Set the default password timing factor.
     *
     * Mutates the shared hasher instance held by the HashManager;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setTime(int $time): static
    {
        $this->time = $time;

        return $this;
    }

    /**
     * Set the default password threads factor.
     *
     * Mutates the shared hasher instance held by the HashManager;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setThreads(int $threads): static
    {
        $this->threads = $threads;

        return $this;
    }

    /**
     * Extract the memory cost value from the options array.
     *
     * @param array<string, mixed> $options
     */
    protected function memory(array $options): int
    {
        return $options['memory'] ?? $this->memory;
    }

    /**
     * Extract the time cost value from the options array.
     *
     * @param array<string, mixed> $options
     */
    protected function time(array $options): int
    {
        return $options['time'] ?? $this->time;
    }

    /**
     * Extract the thread's value from the options array.
     *
     * @param array<string, mixed> $options
     */
    protected function threads(array $options): int
    {
        if (defined('PASSWORD_ARGON2_PROVIDER') && PASSWORD_ARGON2_PROVIDER === 'sodium') { // @phpstan-ignore identical.alwaysFalse (platform-specific constant), booleanAnd.alwaysFalse (platform-specific constant)
            return 1;
        }

        return (int) ($options['threads'] ?? $this->threads);
    }
}
