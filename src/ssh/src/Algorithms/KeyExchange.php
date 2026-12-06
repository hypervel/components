<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

enum KeyExchange: string
{
    case Curve25519Sha256 = 'curve25519-sha256';
    case Curve25519Sha256Libssh = 'curve25519-sha256@libssh.org';
    case EcdhSha2Nistp256 = 'ecdh-sha2-nistp256';
    case EcdhSha2Nistp384 = 'ecdh-sha2-nistp384';
    case EcdhSha2Nistp521 = 'ecdh-sha2-nistp521';
    case DiffieHellmanGroupExchangeSha256 = 'diffie-hellman-group-exchange-sha256';
    case DiffieHellmanGroup14Sha256 = 'diffie-hellman-group14-sha256';
    case DiffieHellmanGroup14Sha1 = 'diffie-hellman-group14-sha1';
    case DiffieHellmanGroup1Sha1 = 'diffie-hellman-group1-sha1';

    /**
     * Get the algorithm security level.
     */
    public function securityLevel(): AlgorithmSecurity
    {
        return match ($this) {
            self::DiffieHellmanGroup1Sha1 => AlgorithmSecurity::Insecure,
            self::DiffieHellmanGroup14Sha1 => AlgorithmSecurity::Legacy,
            default => AlgorithmSecurity::Modern,
        };
    }

    /**
     * Determine if the algorithm is legacy or insecure.
     */
    public function legacy(): bool
    {
        return $this->securityLevel() !== AlgorithmSecurity::Modern;
    }

    /**
     * Get a human-readable label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Curve25519Sha256 => 'Curve25519-SHA256',
            self::Curve25519Sha256Libssh => 'Curve25519-SHA256 (libssh)',
            self::EcdhSha2Nistp256 => 'ECDH-SHA2-NISTP256',
            self::EcdhSha2Nistp384 => 'ECDH-SHA2-NISTP384',
            self::EcdhSha2Nistp521 => 'ECDH-SHA2-NISTP521',
            self::DiffieHellmanGroupExchangeSha256 => 'DH Group Exchange SHA256',
            self::DiffieHellmanGroup14Sha256 => 'DH Group14 SHA256',
            self::DiffieHellmanGroup14Sha1 => 'DH Group14 SHA1',
            self::DiffieHellmanGroup1Sha1 => 'DH Group1 SHA1',
        };
    }
}
