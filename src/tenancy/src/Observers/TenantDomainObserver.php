<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;

class TenantDomainObserver
{
    /**
     * Proof state that must be established after creation.
     *
     * @var list<string>
     */
    protected const array INITIAL_PROOF_FIELDS = [
        'verification_token',
        'is_verified',
        'verified_at',
        'is_validated',
        'validated_at',
        'activated_at',
        'verification_checked_at',
        'verification_outcome',
        'validation_outcome',
        'verification_failures',
    ];

    /**
     * Create the tenant-domain observer.
     */
    public function __construct(
        protected DomainNormalizer $normalizer,
        protected Repository $config,
        protected SurfaceMatcher $surfaces,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Shape a new tenant domain.
     */
    public function creating(TenantDomain $domain): void
    {
        $this->guardLandlordOwnership($domain);
        $this->guardLandlordRole($domain);

        $proofFields = array_values(array_intersect(
            self::INITIAL_PROOF_FIELDS,
            array_keys($domain->getAttributes()),
        ));

        if ($proofFields !== []) {
            throw InvalidDomainException::initialProofState($proofFields);
        }

        $this->shape($domain);

        if ($domain->isPlatformManaged()) {
            $this->trustPlatformDomain($domain);
        } else {
            $this->resetCustomProof($domain, rotateToken: true);
        }
    }

    /**
     * Shape and protect an existing tenant domain.
     */
    public function updating(TenantDomain $domain): void
    {
        $wasPlatform = $domain->getRawOriginal('platform_domain_key') !== null;

        if ($domain->isDirty('tenant_id')) {
            throw InvalidDomainException::immutableOwnership();
        }

        if ($domain->isDirty('type')) {
            $this->guardLandlordRole($domain);
        }

        if ($domain->isDirty('platform_domain_key')) {
            throw InvalidDomainException::immutablePlatformIdentity(
                'platform_domain_key',
            );
        }

        if ($wasPlatform
            && ! $domain->isRecomposing()
            && $domain->isDirty([
                'domain',
                'subdomain',
                'base_domain',
                'type',
            ])) {
            throw InvalidDomainException::immutablePlatformIdentity(
                'domain/subdomain/base_domain/type',
            );
        }

        $hostnameChanged = $domain->isDirty('domain');
        $typeChanged = $domain->isDirty('type');

        $this->shape($domain);

        if ($domain->isPlatformManaged() && $domain->isRecomposing()) {
            $this->trustPlatformDomain($domain);
        } elseif (! $domain->isPlatformManaged()) {
            if ($hostnameChanged) {
                $this->resetCustomProof($domain, rotateToken: true);
            } elseif ($typeChanged) {
                $domain->setAttribute('is_validated', false);
                $domain->setAttribute('validated_at', null);
                $domain->setAttribute('validation_outcome', null);
                $domain->setAttribute('activated_at', null);
            }
        }
    }

    /**
     * Normalize and validate the row's ownership shape.
     */
    protected function shape(TenantDomain $domain): void
    {
        $composition = [
            $domain->getAttribute('platform_domain_key'),
            $domain->getAttribute('subdomain'),
            $domain->getAttribute('base_domain'),
        ];
        $present = array_filter(
            $composition,
            static fn (mixed $value): bool => $value !== null,
        );

        if ($present !== [] && count($present) !== count($composition)) {
            throw InvalidDomainException::partialPlatformComposition();
        }

        $role = $this->role($domain);

        if ($present === []) {
            $normalized = $this->normalizer->normalize(
                (string) $domain->getAttribute('domain'),
            );
        } else {
            $base = $this->normalizer->normalize(
                (string) $domain->getAttribute('base_domain'),
            );
            $normalized = $this->normalizer->compose(
                (string) $domain->getAttribute('subdomain'),
                $base,
            );
            $domain->setAttribute('base_domain', $base->hostname);
        }

        $this->guardLandlordBoundary($normalized->registrableDomain);

        $domain->setAttribute('domain', $normalized->hostname);
        $domain->setAttribute(
            'registrable_domain',
            $normalized->registrableDomain,
        );
        $domain->setAttribute(
            'is_primary',
            (bool) ($domain->getAttribute('is_primary') ?? false),
        );

        if ($domain->getAttribute('canonical_behavior') === null) {
            $domain->setAttribute(
                'canonical_behavior',
                DomainCanonicalBehavior::from(
                    (string) $role['canonical_default'],
                ),
            );
        }

        if ($domain->getAttribute('is_primary') === true) {
            $domain->setAttribute(
                'canonical_behavior',
                DomainCanonicalBehavior::Serve,
            );
        }

        $domain->setAttribute(
            'primary_slot',
            $domain->getAttribute('is_primary') === true
                ? 'type:' . $domain->getAttribute('type')
                : 'domain:' . $domain->getKey(),
        );
    }

    /**
     * Return the configured domain role.
     *
     * @return array<string, mixed>
     */
    protected function role(TenantDomain $domain): array
    {
        $type = $domain->getAttribute('type');
        $roles = $this->config->array('tenancy.roles');
        $role = is_string($type) ? ($roles[$type] ?? null) : null;

        if (! is_array($role)) {
            throw MisconfigurationException::because(
                "tenant domain type [{$type}] does not name a configured role.",
            );
        }

        return $role;
    }

    /**
     * Reset proof when a custom hostname changes.
     */
    protected function resetCustomProof(
        TenantDomain $domain,
        bool $rotateToken,
    ): void {
        if ($rotateToken) {
            $domain->setAttribute(
                'verification_token',
                bin2hex(random_bytes(32)),
            );
        }

        $domain->setAttribute('is_verified', false);
        $domain->setAttribute('verified_at', null);
        $domain->setAttribute('is_validated', false);
        $domain->setAttribute('validated_at', null);
        $domain->setAttribute('activated_at', null);
        $domain->setAttribute('verification_checked_at', null);
        $domain->setAttribute('verification_outcome', null);
        $domain->setAttribute('validation_outcome', null);
        $domain->setAttribute('verification_failures', 0);
    }

    /**
     * Apply config-trusted platform state.
     */
    protected function trustPlatformDomain(TenantDomain $domain): void
    {
        $this->ensurePlatformStateMatchesConfiguration($domain);

        $now = CarbonImmutable::now();

        $domain->setAttribute('verification_token', null);
        $domain->setAttribute('is_verified', true);
        $domain->setAttribute('verified_at', $now);
        $domain->setAttribute('is_validated', true);
        $domain->setAttribute('validated_at', $now);
        $domain->setAttribute(
            'activated_at',
            $domain->getAttribute('disabled_at') === null ? $now : null,
        );
        $domain->setAttribute('verification_checked_at', null);
        $domain->setAttribute('verification_outcome', null);
        $domain->setAttribute('validation_outcome', null);
        $domain->setAttribute('verification_failures', 0);
    }

    /**
     * Keep the landlord tenant outside tenant-domain ownership.
     */
    protected function guardLandlordOwnership(TenantDomain $domain): void
    {
        $tenantKey = $domain->getAttribute('tenant_id');

        if (! is_string($tenantKey) || $tenantKey === '') {
            $tenantKey = $this->tenancy->tenantKey();
        }

        if ($tenantKey === Tenant::LANDLORD_KEY) {
            throw InvalidDomainException::landlordOwnership();
        }
    }

    /**
     * Keep the landlord role outside tenant-domain rows.
     */
    protected function guardLandlordRole(TenantDomain $domain): void
    {
        if ($domain->getAttribute('type') === DomainRole::LANDLORD_NAME) {
            throw InvalidDomainException::landlordRole();
        }
    }

    /**
     * Ensure platform state matches current configuration.
     */
    protected function ensurePlatformStateMatchesConfiguration(TenantDomain $domain): void
    {
        $key = $domain->getAttribute('platform_domain_key');
        $platformDomains = $this->config->array(
            'tenancy.domains.platform_domains',
        );
        $platformDomain = is_string($key)
            ? ($platformDomains[$key] ?? null)
            : null;

        if (! is_array($platformDomain)) {
            throw InvalidDomainException::unknownPlatformDomain((string) $key);
        }

        $baseDomain = $platformDomain['base_domain'] ?? null;
        $role = $platformDomain['role'] ?? null;

        if (! is_string($baseDomain) || ! is_string($role)) {
            throw MisconfigurationException::because(
                "tenancy.domains.platform_domains.{$key} must define string base_domain and role values.",
            );
        }

        if ($role === DomainRole::LANDLORD_NAME) {
            throw InvalidDomainException::landlordRole();
        }

        $expectedBase = $this->normalizer->normalize($baseDomain)->hostname;
        $actualBase = (string) $domain->getAttribute('base_domain');

        if ($actualBase !== $expectedBase) {
            throw InvalidDomainException::platformConfigurationMismatch(
                $key,
                'base_domain',
                $expectedBase,
                $actualBase,
            );
        }

        $actualRole = (string) $domain->getAttribute('type');

        if ($actualRole !== $role) {
            throw InvalidDomainException::platformConfigurationMismatch(
                $key,
                'role',
                $role,
                $actualRole,
            );
        }
    }

    /**
     * Keep tenant domains outside the landlord trust boundary.
     */
    protected function guardLandlordBoundary(string $registrableDomain): void
    {
        if ($this->surfaces->isLandlordRegistrableDomain(
            $registrableDomain,
        )) {
            throw InvalidDomainException::forInput(
                $registrableDomain,
                'tenant domains cannot share the landlord registrable domain',
            );
        }
    }
}
