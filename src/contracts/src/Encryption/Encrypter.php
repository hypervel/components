<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Encryption;

use SensitiveParameter;

interface Encrypter extends StringEncrypter
{
    /**
     * Encrypt the given value.
     *
     * @throws EncryptException
     */
    public function encrypt(#[SensitiveParameter] mixed $value, bool $serialize = true): string;

    /**
     * Decrypt the given value.
     *
     * @return ($unserialize is false ? string : mixed)
     *
     * @throws DecryptException
     */
    public function decrypt(string $payload, bool $unserialize = true): mixed;

    /**
     * Get the encryption key that the encrypter is currently using.
     */
    public function getKey(): string;

    /**
     * Get the current encryption key and all previous encryption keys.
     *
     * @return non-empty-list<string>
     */
    public function getAllKeys(): array;

    /**
     * Get the previous encryption keys.
     *
     * @return list<string>
     */
    public function getPreviousKeys(): array;
}
