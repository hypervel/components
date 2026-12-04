<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

enum Compression: string
{
    case None = 'none';
    case Zlib = 'zlib';
    case ZlibOpenSsh = 'zlib@openssh.com';

    /**
     * Get the algorithm security level.
     */
    public function securityLevel(): AlgorithmSecurity
    {
        return AlgorithmSecurity::Modern;
    }

    /**
     * Determine if the algorithm is legacy or insecure.
     */
    public function legacy(): bool
    {
        return false;
    }

    /**
     * Get a human-readable label.
     */
    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::Zlib => 'zlib',
            self::ZlibOpenSsh => 'zlib@openssh.com',
        };
    }
}
