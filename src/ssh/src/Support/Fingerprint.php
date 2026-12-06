<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use InvalidArgumentException;

use function hash_equals;
use function str_starts_with;

abstract readonly class Fingerprint
{
    public function __construct(
        protected string $sha256
    ) {
        if (! str_starts_with($sha256, 'SHA256:')) {
            throw new InvalidArgumentException('SSH fingerprints must use OpenSSH SHA256 format.');
        }
    }

    /**
     * Create a fingerprint from a SHA256 value with or without the OpenSSH prefix.
     */
    public static function fromSha256(string $fingerprint): static
    {
        return new static(str_starts_with($fingerprint, 'SHA256:')
            ? $fingerprint
            : 'SHA256:' . $fingerprint);
    }

    /**
     * Get the OpenSSH SHA256 fingerprint.
     */
    public function sha256(): string
    {
        return $this->sha256;
    }

    /**
     * Determine if this fingerprint equals another fingerprint.
     */
    public function equals(self $fingerprint): bool
    {
        return hash_equals($this->sha256, $fingerprint->sha256);
    }

    /**
     * Get the fingerprint as a string.
     */
    public function __toString(): string
    {
        return $this->sha256;
    }
}
