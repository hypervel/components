<?php

declare(strict_types=1);

namespace Hypervel\Hashing;

use Hypervel\Contracts\Hashing\Hasher;
use Hypervel\Support\Manager;
use SensitiveParameter;
use UnitEnum;

use function method_exists;

/**
 * @mixin Hasher
 */
class HashManager extends Manager implements Hasher
{
    /**
     * Create an instance of the Bcrypt hash Driver.
     */
    public function createBcryptDriver(): BcryptHasher
    {
        return new BcryptHasher($this->config->array('hashing.bcrypt'));
    }

    /**
     * Create an instance of the Argon2i hash Driver.
     */
    public function createArgonDriver(): ArgonHasher
    {
        return new ArgonHasher($this->config->array('hashing.argon'));
    }

    /**
     * Create an instance of the Argon2id hash Driver.
     */
    public function createArgon2idDriver(): Argon2IdHasher
    {
        return new Argon2IdHasher($this->config->array('hashing.argon'));
    }

    /**
     * Get a hasher driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): Hasher
    {
        return parent::driver($driver);
    }

    /**
     * Get information about the given hashed value.
     */
    public function info(string $hashedValue): array
    {
        return $this->driver()->info($hashedValue);
    }

    /**
     * Hash the given value.
     */
    public function make(#[SensitiveParameter] string $value, array $options = []): string
    {
        return $this->driver()->make($value, $options);
    }

    /**
     * Check the given plain value against a hash.
     */
    public function check(#[SensitiveParameter] string $value, ?string $hashedValue, array $options = []): bool
    {
        return $this->driver()->check($value, $hashedValue, $options);
    }

    /**
     * Check if the given hash has been hashed using the given options.
     */
    public function needsRehash(?string $hashedValue, array $options = []): bool
    {
        return $this->driver()->needsRehash($hashedValue, $options);
    }

    /**
     * Determine if a given string is already hashed.
     */
    public function isHashed(#[SensitiveParameter] string $value): bool
    {
        return $this->driver()->info($value)['algo'] !== null;
    }

    /**
     * Verifies that the configuration is less than or equal to what is configured.
     *
     * @internal
     */
    public function verifyConfiguration(string $hashedValue): bool
    {
        $driver = $this->driver();

        if (method_exists($driver, 'verifyConfiguration')) {
            return $driver->verifyConfiguration($hashedValue);
        }

        return true;
    }

    /**
     * Get the default driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->string('hashing.driver');
    }
}
