<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Keys;

use Hypervel\Ssh\Keys\Exceptions\InvalidKeyException;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\RSA;

use function count;
use function is_array;
use function preg_split;
use function trim;

class KeyPair
{
    public function __construct(
        protected PrivateKey $privateKey,
        protected PublicKey $publicKey,
    ) {
        $this->ensurePartsMatch($privateKey, $publicKey);
    }

    /**
     * Generate a new SSH key pair.
     */
    public static function generate(
        KeyType $type = KeyType::Ed25519,
        int $bits = 4096,
        EcdsaCurve $curve = EcdsaCurve::Nistp256,
        ?string $comment = null,
    ): static {
        $privateKey = match ($type) {
            KeyType::Ed25519 => new PrivateKey(EC::createKey('Ed25519')),
            KeyType::Rsa => new PrivateKey(RSA::createKey($bits)),
            KeyType::Ecdsa => new PrivateKey(EC::createKey($curve->value)),
        };

        if ($comment !== null) {
            $privateKey = PrivateKey::fromString($privateKey->toOpenSsh(comment: $comment));
        }

        $publicKey = $privateKey->publicKey();
        if ($comment !== null) {
            $publicKey = PublicKey::fromString($publicKey->toOpenSsh($comment));
        }

        return new static($privateKey, $publicKey);
    }

    /**
     * Create a key pair from matching private and public key parts.
     */
    public static function fromParts(PrivateKey $privateKey, PublicKey $publicKey): static
    {
        return new static($privateKey, $publicKey);
    }

    /**
     * Get the private key.
     */
    public function privateKey(): PrivateKey
    {
        return $this->privateKey;
    }

    /**
     * Get the public key.
     */
    public function publicKey(): PublicKey
    {
        return $this->publicKey;
    }

    /**
     * Get the key fingerprint.
     */
    public function fingerprint(): KeyFingerprint
    {
        return $this->publicKey->fingerprint();
    }

    /**
     * Get the key type.
     */
    public function type(): KeyType
    {
        return $this->publicKey->type();
    }

    /**
     * Get the key comment.
     */
    public function comment(): ?string
    {
        return $this->publicKey->comment();
    }

    /**
     * Ensure a private key and public key describe the same key material.
     */
    protected function ensurePartsMatch(PrivateKey $privateKey, PublicKey $publicKey): void
    {
        if ($this->keyMaterial($privateKey->publicKey()) !== $this->keyMaterial($publicKey)) {
            throw new InvalidKeyException('The SSH public key does not match the private key.');
        }
    }

    /**
     * Get comparable OpenSSH key material without the comment.
     */
    protected function keyMaterial(PublicKey $publicKey): string
    {
        $parts = preg_split('/\s+/', trim($publicKey->toOpenSsh()), 3);

        if (! is_array($parts) || count($parts) < 2) {
            throw new InvalidKeyException('The SSH public key could not be compared.');
        }

        return $parts[0] . ' ' . $parts[1];
    }
}
