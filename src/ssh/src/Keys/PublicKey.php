<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Keys;

use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use Hypervel\Ssh\Keys\Exceptions\UnsupportedKeyTypeException;
use phpseclib3\Crypt\Common\PublicKey as PhpseclibPublicKey;
use phpseclib3\Crypt\DSA\PublicKey as DsaPublicKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoKeyLoadedException;
use Throwable;

use function is_string;
use function method_exists;
use function str_starts_with;

class PublicKey
{
    public function __construct(
        protected PhpseclibPublicKey $key,
    ) {
        $this->assertSupported();
    }

    /**
     * Load a public key from a string.
     */
    public static function fromString(string $key): static
    {
        try {
            $loadedKey = PublicKeyLoader::loadPublicKey($key);
        } catch (NoKeyLoadedException $exception) {
            throw new InvalidKeyException('The SSH public key could not be read.', previous: $exception);
        } catch (Throwable $exception) {
            throw new InvalidKeyException('The SSH public key could not be read.', previous: $exception);
        }

        return new static($loadedKey);
    }

    /**
     * Get the key fingerprint.
     */
    public function fingerprint(): KeyFingerprint
    {
        $fingerprint = $this->key->getFingerprint('sha256');

        if (! is_string($fingerprint)) {
            throw new InvalidKeyException('The SSH public key fingerprint could not be calculated.');
        }

        return KeyFingerprint::fromSha256($fingerprint);
    }

    /**
     * Get the key type.
     */
    public function type(): KeyType
    {
        $openSsh = $this->toOpenSsh();

        return match (true) {
            str_starts_with($openSsh, 'ssh-ed25519 ') => KeyType::Ed25519,
            str_starts_with($openSsh, 'ssh-rsa '),
            str_starts_with($openSsh, 'rsa-sha2-256 '),
            str_starts_with($openSsh, 'rsa-sha2-512 ') => KeyType::Rsa,
            str_starts_with($openSsh, 'ecdsa-sha2-') => KeyType::Ecdsa,
            str_starts_with($openSsh, 'ssh-dss ') => throw new UnsupportedKeyTypeException('DSA SSH keys are not supported.'),
            default => throw new UnsupportedKeyTypeException('The SSH public key type is not supported.'),
        };
    }

    /**
     * Get the key comment.
     */
    public function comment(): ?string
    {
        if (! method_exists($this->key, 'getComment')) {
            return null;
        }

        $comment = $this->key->getComment();

        return is_string($comment) && $comment !== '' ? $comment : null;
    }

    /**
     * Export the public key in OpenSSH authorized_keys format.
     */
    public function toOpenSsh(?string $comment = null): string
    {
        $comment ??= $this->comment();
        $options = $comment === null ? [] : ['comment' => $comment];
        $key = $this->key->toString('OpenSSH', $options);

        if (! is_string($key)) {
            throw new InvalidKeyException('The SSH public key could not be exported.');
        }

        return $key;
    }

    /**
     * Export the public key in PKCS8 format.
     */
    public function toPkcs8(): string
    {
        $key = $this->key->toString('PKCS8');

        if (! is_string($key)) {
            throw new InvalidKeyException('The SSH public key could not be exported.');
        }

        return $key;
    }

    /**
     * Get the wrapped phpseclib public key.
     */
    protected function toPhpseclib(): PhpseclibPublicKey
    {
        return $this->key;
    }

    /**
     * Reject key types the package does not support.
     */
    protected function assertSupported(): void
    {
        if ($this->key instanceof DsaPublicKey) {
            throw new UnsupportedKeyTypeException('DSA SSH keys are not supported.');
        }
    }
}
