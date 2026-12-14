<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Auth;

use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\Keys\PublicKey;

use function hash;

class PrivateKeyCredential extends Credential
{
    public function __construct(
        protected PrivateKey $privateKey,
        protected ?PublicKey $publicKey = null,
    ) {
        if ($publicKey !== null) {
            // Pool selection uses the supplied public key, so it must belong to this private key.
            KeyPair::fromParts($privateKey, $publicKey);
        }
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
        return $this->publicKey ?? $this->privateKey->publicKey();
    }

    /**
     * Get a stable, non-secret fingerprint for pool identity.
     */
    public function fingerprintForPooling(): string
    {
        return hash('sha256', 'private-key|' . $this->publicKey()->fingerprint()->sha256());
    }

    /**
     * Redact credential debug output.
     */
    public function __debugInfo(): array
    {
        return [
            'privateKey' => '[redacted]',
        ];
    }
}
