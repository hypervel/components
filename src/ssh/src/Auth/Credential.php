<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Auth;

use JsonSerializable;

abstract class Credential implements JsonSerializable
{
    /**
     * Get a stable, non-secret fingerprint for pool identity.
     */
    abstract public function fingerprintForPooling(): string;

    /**
     * Redact credential debug output.
     */
    public function __debugInfo(): array
    {
        return [
            'credential' => '[redacted]',
        ];
    }

    /**
     * Redact credential string output.
     */
    public function __toString(): string
    {
        return '[redacted]';
    }

    /**
     * Redact credential JSON output.
     */
    public function jsonSerialize(): string
    {
        return '[redacted]';
    }
}
