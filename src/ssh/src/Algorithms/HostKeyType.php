<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

enum HostKeyType: string
{
    case Ed25519 = 'ssh-ed25519';
    case RsaSha2_512 = 'rsa-sha2-512';
    case RsaSha2_256 = 'rsa-sha2-256';
    case Rsa = 'ssh-rsa';
    case EcdsaSha2Nistp256 = 'ecdsa-sha2-nistp256';
    case EcdsaSha2Nistp384 = 'ecdsa-sha2-nistp384';
    case EcdsaSha2Nistp521 = 'ecdsa-sha2-nistp521';
    case Dss = 'ssh-dss';

    /**
     * Get the algorithm security level.
     */
    public function securityLevel(): AlgorithmSecurity
    {
        return match ($this) {
            self::Dss => AlgorithmSecurity::Insecure,
            self::Rsa => AlgorithmSecurity::Legacy,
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
            self::Ed25519 => 'ED25519',
            self::RsaSha2_512 => 'RSA-SHA2-512',
            self::RsaSha2_256 => 'RSA-SHA2-256',
            self::Rsa => 'RSA-SHA1',
            self::EcdsaSha2Nistp256 => 'ECDSA-SHA2-NISTP256',
            self::EcdsaSha2Nistp384 => 'ECDSA-SHA2-NISTP384',
            self::EcdsaSha2Nistp521 => 'ECDSA-SHA2-NISTP521',
            self::Dss => 'DSS',
        };
    }
}
