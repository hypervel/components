<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Keys;

use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use Hypervel\Ssh\Keys\Exceptions\InvalidPassphraseException;
use phpseclib3\Crypt\Common\PrivateKey as PhpseclibPrivateKey;
use phpseclib3\Crypt\Common\PublicKey as PhpseclibPublicKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoKeyLoadedException;
use SensitiveParameter;
use Throwable;

class SshKey
{
    /**
     * Load a public or private key from a string.
     */
    public static function fromString(#[SensitiveParameter] string $key, #[SensitiveParameter] ?string $passphrase = null): PublicKey|PrivateKey
    {
        try {
            $loadedKey = $passphrase === null
                ? PublicKeyLoader::load($key)
                : PublicKeyLoader::load($key, $passphrase);
        } catch (NoKeyLoadedException $exception) {
            if ($passphrase !== null) {
                throw new InvalidPassphraseException('The SSH key passphrase is invalid.', previous: $exception);
            }

            throw new InvalidKeyException('The SSH key could not be read.', previous: $exception);
        } catch (Throwable $exception) {
            throw new InvalidKeyException('The SSH key could not be read.', previous: $exception);
        }

        return match (true) {
            $loadedKey instanceof PhpseclibPrivateKey => new PrivateKey($loadedKey),
            $loadedKey instanceof PhpseclibPublicKey => new PublicKey($loadedKey),
            default => throw new InvalidKeyException('The SSH key could not be read.'),
        };
    }
}
