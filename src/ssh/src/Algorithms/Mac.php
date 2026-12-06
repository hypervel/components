<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

enum Mac: string
{
    case HmacSha2_256Etm = 'hmac-sha2-256-etm@openssh.com';
    case HmacSha2_512Etm = 'hmac-sha2-512-etm@openssh.com';
    case HmacSha2_256 = 'hmac-sha2-256';
    case HmacSha2_512 = 'hmac-sha2-512';
    case HmacSha1Etm = 'hmac-sha1-etm@openssh.com';
    case HmacSha1 = 'hmac-sha1';
    case HmacMd5 = 'hmac-md5';

    /**
     * Get the algorithm security level.
     */
    public function securityLevel(): AlgorithmSecurity
    {
        return match ($this) {
            self::HmacMd5 => AlgorithmSecurity::Insecure,
            self::HmacSha1Etm, self::HmacSha1 => AlgorithmSecurity::Legacy,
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
            self::HmacSha2_256Etm => 'HMAC-SHA2-256-ETM',
            self::HmacSha2_512Etm => 'HMAC-SHA2-512-ETM',
            self::HmacSha2_256 => 'HMAC-SHA2-256',
            self::HmacSha2_512 => 'HMAC-SHA2-512',
            self::HmacSha1Etm => 'HMAC-SHA1-ETM',
            self::HmacSha1 => 'HMAC-SHA1',
            self::HmacMd5 => 'HMAC-MD5',
        };
    }
}
