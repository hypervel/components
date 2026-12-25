<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Keys;

use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use Hypervel\Ssh\Keys\Exceptions\InvalidPassphraseException;
use Hypervel\Ssh\Keys\Exceptions\UnsupportedKeyTypeException;
use JsonSerializable;
use phpseclib3\Crypt\Common\PrivateKey as PhpseclibPrivateKey;
use phpseclib3\Crypt\Common\PublicKey as PhpseclibPublicKey;
use phpseclib3\Crypt\DSA\PrivateKey as DsaPrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\BadDecryptionException;
use phpseclib3\Exception\NoKeyLoadedException;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use function is_string;
use function method_exists;

class PrivateKey implements JsonSerializable
{
    protected SensitiveParameterValue $key;

    protected ?PublicKey $publicKey = null;

    public function __construct(
        #[SensitiveParameter]
        PhpseclibPrivateKey $key,
    ) {
        if ($key instanceof DsaPrivateKey) {
            throw new UnsupportedKeyTypeException('DSA SSH keys are not supported.');
        }

        // Passwords protect serialized key files; the in-memory key should not retain them.
        $this->key = new SensitiveParameterValue($key->withPassword());
    }

    /**
     * Load a private key from a string.
     */
    public static function fromString(#[SensitiveParameter] string $key, #[SensitiveParameter] ?string $passphrase = null): static
    {
        try {
            $loadedKey = $passphrase === null
                ? PublicKeyLoader::loadPrivateKey($key)
                : PublicKeyLoader::loadPrivateKey($key, $passphrase);
        } catch (BadDecryptionException $exception) {
            throw new InvalidPassphraseException('The SSH private key passphrase is invalid.', previous: $exception);
        } catch (NoKeyLoadedException $exception) {
            if ($passphrase !== null) {
                throw new InvalidPassphraseException('The SSH private key passphrase is invalid.', previous: $exception);
            }

            throw new InvalidKeyException('The SSH private key could not be read.', previous: $exception);
        } catch (Throwable $exception) {
            throw new InvalidKeyException('The SSH private key could not be read.', previous: $exception);
        }

        return new static($loadedKey);
    }

    /**
     * Get the public key.
     */
    public function publicKey(): PublicKey
    {
        if ($this->publicKey !== null) {
            return $this->publicKey;
        }

        $publicKey = $this->toPhpseclib()->getPublicKey();

        if (! $publicKey instanceof PhpseclibPublicKey) {
            throw new InvalidKeyException('The SSH public key could not be derived.');
        }

        return $this->publicKey = new PublicKey($publicKey);
    }

    /**
     * Get the key fingerprint.
     */
    public function fingerprint(): KeyFingerprint
    {
        return $this->publicKey()->fingerprint();
    }

    /**
     * Get the key type.
     */
    public function type(): KeyType
    {
        return $this->publicKey()->type();
    }

    /**
     * Get the key comment.
     */
    public function comment(): ?string
    {
        if (! method_exists($this->toPhpseclib(), 'getComment')) {
            return $this->publicKey()->comment();
        }

        $comment = $this->toPhpseclib()->getComment();

        return is_string($comment) && $comment !== '' ? $comment : $this->publicKey()->comment();
    }

    /**
     * Export the private key in OpenSSH format.
     */
    public function toOpenSsh(#[SensitiveParameter] ?string $passphrase = null, ?string $comment = null): string
    {
        $key = $this->keyForExport($passphrase);
        $options = ['comment' => $comment ?? $this->comment()];
        $contents = $key->toString('OpenSSH', $options);

        if (! is_string($contents)) {
            throw new InvalidKeyException('The SSH private key could not be exported.');
        }

        return $contents;
    }

    /**
     * Export the private key in PKCS8 format.
     */
    public function toPkcs8(#[SensitiveParameter] ?string $passphrase = null): string
    {
        $key = $this->keyForExport($passphrase);
        $contents = $key->toString('PKCS8');

        if (! is_string($contents)) {
            throw new InvalidKeyException('The SSH private key could not be exported.');
        }

        return $contents;
    }

    /**
     * Prepare the key for export with the requested passphrase.
     */
    protected function keyForExport(#[SensitiveParameter] ?string $passphrase): PhpseclibPrivateKey
    {
        // @TODO: Remove this guard once our minimum phpseclib version includes the fix for
        // https://github.com/phpseclib/phpseclib/security/advisories/GHSA-q56q-6rj9-j952.
        if ($passphrase === '0') {
            throw new InvalidPassphraseException('The private key cannot be encrypted with the supplied passphrase.');
        }

        return $this->toPhpseclib()->withPassword($passphrase ?? false);
    }

    /**
     * Redact JSON encoding.
     */
    public function jsonSerialize(): string
    {
        return '[redacted]';
    }

    /**
     * Redact debug output.
     */
    public function __debugInfo(): array
    {
        return [
            'privateKey' => '[redacted]',
        ];
    }

    /**
     * Redact string output.
     */
    public function __toString(): string
    {
        return '[redacted]';
    }

    /**
     * Get the wrapped phpseclib private key.
     */
    protected function toPhpseclib(): PhpseclibPrivateKey
    {
        $key = $this->key->getValue();

        if (! $key instanceof PhpseclibPrivateKey) {
            throw new InvalidKeyException('The SSH private key is invalid.');
        }

        return $key;
    }
}
