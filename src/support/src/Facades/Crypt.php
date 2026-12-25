<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static bool appearsEncrypted(mixed $value)
 * @method static ($unserialize is false ? string : mixed) decrypt(string $payload, bool $unserialize = true)
 * @method static string decryptString(string $payload)
 * @method static string encrypt(mixed $value, bool $serialize = true)
 * @method static string encryptString(string $value)
 * @method static string generateKey(string $cipher)
 * @method static array<int, string> getAllKeys()
 * @method static string getKey()
 * @method static array<int, string> getPreviousKeys()
 * @method static \Hypervel\Encryption\Encrypter previousKeys(array<array-key, string> $keys)
 * @method static bool supported(string $key, string $cipher)
 *
 * @see \Hypervel\Encryption\Encrypter
 */
class Crypt extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'encrypter';
    }
}
