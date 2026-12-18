<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function is_array;
use function is_string;
use function rtrim;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

class SurfaceMatcher
{
    /**
     * The normalized configured surfaces.
     *
     * @var null|array<string, SurfaceMatch>
     */
    protected ?array $surfaces = null;

    /**
     * The configured landlord hostname.
     */
    protected ?string $landlordHostname = null;

    /**
     * The configured landlord registrable domain.
     */
    protected ?string $landlordRegistrableDomain = null;

    /**
     * Create the configured-surface matcher.
     */
    public function __construct(
        protected Repository $config,
        protected DomainRoleRegistry $roles,
        protected DomainNormalizer $normalizer,
    ) {
    }

    /**
     * Match an exact configured surface hostname.
     */
    public function match(string $hostname): ?SurfaceMatch
    {
        $hostname = strtolower(rtrim($hostname, '.'));

        if (str_starts_with($hostname, '[')) {
            try {
                $hostname = $this->normalizer
                    ->normalizeSurfaceHostname($hostname);
            } catch (InvalidDomainException) {
                return null;
            }
        }

        return $this->surfaces()[$hostname] ?? null;
    }

    /**
     * Determine whether a registrable domain is the landlord boundary.
     */
    public function isLandlordRegistrableDomain(
        string $registrableDomain,
    ): bool {
        $this->surfaces();

        return $this->landlordRegistrableDomain !== null
            && $this->landlordRegistrableDomain === $registrableDomain;
    }

    /**
     * Determine whether a hostname is inside the landlord's registrable domain.
     */
    public function isWithinLandlordBoundary(string $hostname): bool
    {
        $landlord = $this->landlordRegistrableDomain();

        if ($landlord === null) {
            return false;
        }

        $hostname = strtolower(rtrim($hostname, '.'));

        // A hostname ends with its registrable domain, so only the landlord's own names need the suffix list.
        if ($hostname !== $landlord && ! str_ends_with($hostname, '.' . $landlord)) {
            return false;
        }

        try {
            return $this->normalizer->normalize($hostname)->registrableDomain === $landlord;
        } catch (InvalidDomainException) {
            return false;
        }
    }

    /**
     * Return the proved serving hostname for a completed HTTP resolution.
     */
    public function servingHostname(ResolutionOutcome $resolution): ?string
    {
        if ($resolution->domain !== null) {
            return $resolution->domain->hostname;
        }

        if ($resolution->role->isLandlord()) {
            return $this->landlordHostname();
        }

        return null;
    }

    /**
     * Get the configured landlord hostname.
     */
    public function landlordHostname(): ?string
    {
        $this->surfaces();

        return $this->landlordHostname;
    }

    /**
     * Get the configured landlord registrable domain.
     */
    public function landlordRegistrableDomain(): ?string
    {
        $this->surfaces();

        return $this->landlordRegistrableDomain;
    }

    /**
     * Get the normalized configured surfaces.
     *
     * @return array<string, SurfaceMatch>
     */
    protected function surfaces(): array
    {
        if ($this->surfaces !== null) {
            return $this->surfaces;
        }

        $surfaces = [];

        foreach ($this->config->array('tenancy.surfaces') as $role => $hosts) {
            if (! is_string($role) || ! is_array($hosts)) {
                throw MisconfigurationException::because(
                    'tenancy surfaces must map role names to hostname lists. Configure [tenancy.surfaces] as role-name keys with string-hostname arrays.',
                );
            }

            foreach ($hosts as $host) {
                if (! is_string($host)) {
                    throw MisconfigurationException::because(
                        "tenancy surface [{$role}] contains a non-string hostname. Configure every surface hostname as a string.",
                    );
                }

                $hostname = $this->normalizer
                    ->normalizeSurfaceHostname($host);
                $match = new SurfaceMatch(
                    $hostname,
                    $this->roles->get($role),
                );

                $surfaces[$hostname] = $match;

                if ($match->isLandlord()) {
                    $this->landlordHostname = $hostname;
                    $this->landlordRegistrableDomain = $this->normalizer
                        ->normalize($hostname)
                        ->registrableDomain;
                }
            }
        }

        return $this->surfaces = $surfaces;
    }
}
