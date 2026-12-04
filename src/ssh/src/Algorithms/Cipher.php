<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

enum Cipher: string
{
    case Aes256Gcm = 'aes256-gcm@openssh.com';
    case Aes128Gcm = 'aes128-gcm@openssh.com';
    case ChaCha20Poly1305 = 'chacha20-poly1305@openssh.com';
    case Aes256Ctr = 'aes256-ctr';
    case Aes192Ctr = 'aes192-ctr';
    case Aes128Ctr = 'aes128-ctr';
    case Aes256Cbc = 'aes256-cbc';
    case Aes128Cbc = 'aes128-cbc';
    case TripleDesCbc = '3des-cbc';
    case BlowfishCbc = 'blowfish-cbc';
    case Cast128Cbc = 'cast128-cbc';
    case Arcfour256 = 'arcfour256';
    case Arcfour = 'arcfour';

    /**
     * Get the algorithm security level.
     */
    public function securityLevel(): AlgorithmSecurity
    {
        return match ($this) {
            self::Arcfour256, self::Arcfour => AlgorithmSecurity::Insecure,
            self::Aes256Cbc, self::Aes128Cbc, self::TripleDesCbc,
            self::BlowfishCbc, self::Cast128Cbc => AlgorithmSecurity::Legacy,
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
            self::Aes256Gcm => 'AES-256-GCM',
            self::Aes128Gcm => 'AES-128-GCM',
            self::ChaCha20Poly1305 => 'ChaCha20-Poly1305',
            self::Aes256Ctr => 'AES-256-CTR',
            self::Aes192Ctr => 'AES-192-CTR',
            self::Aes128Ctr => 'AES-128-CTR',
            self::Aes256Cbc => 'AES-256-CBC',
            self::Aes128Cbc => 'AES-128-CBC',
            self::TripleDesCbc => '3DES-CBC',
            self::BlowfishCbc => 'Blowfish-CBC',
            self::Cast128Cbc => 'CAST128-CBC',
            self::Arcfour256 => 'RC4-256',
            self::Arcfour => 'RC4',
        };
    }
}
