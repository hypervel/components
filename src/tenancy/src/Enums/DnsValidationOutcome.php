<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

enum DnsValidationOutcome: string
{
    case Valid = 'valid';
    case RecordMissing = 'record_missing';
    case NxDomain = 'nx_domain';
    case Timeout = 'timeout';
    case Malformed = 'malformed';

    /**
     * Determine whether the outcome counts toward automatic disabling.
     */
    public function isAuthoritativeFailure(): bool
    {
        return match ($this) {
            self::RecordMissing, self::NxDomain, self::Malformed => true,
            self::Valid, self::Timeout => false,
        };
    }
}
