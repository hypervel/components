<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class TenantAccessGrantException extends TenancyException
{
    /**
     * Create an exception for a directly owned subject.
     */
    public static function directlyOwned(string $subject): self
    {
        return new self("[{$subject}] is tenant-owned and cannot receive a global access grant. Use its direct tenant_id ownership instead.");
    }

    /**
     * Create an exception for an existing grant.
     */
    public static function alreadyExists(): self
    {
        return new self('A tenant access grant already exists for this subject. Use activate() or changeType() to change the existing grant.');
    }

    /**
     * Create an exception for a missing grant.
     */
    public static function missing(): self
    {
        return new self('No tenant access grant exists for this subject. Use grant() before changing or activating it.');
    }

    /**
     * Create an exception for a subject without a canonical native key.
     */
    public static function invalidSubjectKey(string $subject): self
    {
        return new self("[{$subject}] must have a canonical integer, lowercase UUID, or lowercase ULID primary key to receive a tenant access grant.");
    }

    /**
     * Create an exception for a change to the subject of a grant.
     */
    public static function immutableSubject(): self
    {
        return new self('A tenant access grant cannot change its subject. Revoke it and grant the intended subject instead.');
    }
}
