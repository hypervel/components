<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

class InvalidDomainException extends TenancyException
{
    /**
     * Create an exception for invalid domain input.
     */
    public static function forInput(string $domain, string $reason): self
    {
        return new self("Domain [{$domain}] is invalid: {$reason}. Use a complete hostname without a scheme, path, wildcard, IP address, or trailing public suffix.");
    }

    /**
     * Create an exception for protected proof state supplied during creation.
     *
     * @param list<string> $fields
     */
    public static function initialProofState(array $fields): self
    {
        return new self(
            sprintf(
                'A tenant domain cannot be created with protected proof state [%s]. Create the domain through add() or addPlatform(), then use the domain manager to verify, validate, or activate it.',
                implode(', ', $fields),
            ),
        );
    }

    /**
     * Create an exception for invalid platform composition.
     */
    public static function partialPlatformComposition(): self
    {
        return new self('A platform domain must set platform_domain_key, subdomain, and base_domain together; a custom domain must leave all three null. Use addPlatform() or add() to create the row.');
    }

    /**
     * Create an exception for changing a domain's owning tenant.
     */
    public static function immutableOwnership(): self
    {
        return new self('A tenant domain cannot move to another tenant. Remove it from the current tenant, then use add() or addPlatform() so the destination receives the correct ownership and configuration facts.');
    }

    /**
     * Create an exception for landlord ownership on a tenant-domain row.
     */
    public static function landlordOwnership(): self
    {
        return new self('The landlord tenant cannot own a tenant-domain row. Configure its hostname through tenancy.surfaces.landlord instead.');
    }

    /**
     * Create an exception for the landlord role on a tenant-domain row.
     */
    public static function landlordRole(): self
    {
        return new self('A tenant-domain row cannot use the landlord role. Configure the landlord hostname through tenancy.surfaces.landlord and use a non-landlord role for tenant domains.');
    }

    /**
     * Create an exception for a platform-only mutation.
     */
    public static function immutablePlatformIdentity(string $field): self
    {
        return new self("Platform domain field [{$field}] cannot be changed directly. Use rename(), update config and run rebasePlatform(), or remove the row and call addPlatform().");
    }

    /**
     * Create an exception for a custom-only operation.
     */
    public static function customOnly(string $operation): self
    {
        return new self("Domain operation [{$operation}] applies only to custom domains. Platform domains trust their keyed configuration; use rename(), rebasePlatform(), disable(), or enable().");
    }

    /**
     * Create an exception for a platform rename under another base.
     */
    public static function crossBaseRename(string $domain, string $base): self
    {
        return new self("Platform domain [{$domain}] is not one label beneath [{$base}]. Update the configured base and run rebasePlatform(), or rename within the existing base.");
    }

    /**
     * Create an exception for an unknown platform-domain key.
     */
    public static function unknownPlatformDomain(string $key): self
    {
        return new self("Platform domain key [{$key}] is not configured. Add it to tenancy.domains.platform_domains or use add() for a custom domain.");
    }

    /**
     * Create an exception for platform state that disagrees with config.
     */
    public static function platformConfigurationMismatch(
        string $key,
        string $field,
        string $expected,
        string $actual,
    ): self {
        return new self("Platform domain key [{$key}] expects {$field} [{$expected}], but the row contains [{$actual}]. Restore the configured value, or use disable() or remove() when retiring the row.");
    }

    /**
     * Create an exception for activation before a custom domain is ready.
     */
    public static function notReadyForActivation(string $domain): self
    {
        return new self("Custom domain [{$domain}] is not ready for activation. Verify ownership, validate routing, and enable the domain before activating it.");
    }
}
