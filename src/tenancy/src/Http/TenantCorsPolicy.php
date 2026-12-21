<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;

use function in_array;
use function is_string;
use function parse_url;
use function rtrim;
use function strtolower;

class TenantCorsPolicy
{
    /**
     * Create the tenant CORS policy.
     */
    public function __construct(
        protected Repository $config,
        protected DomainRoleRegistry $roles,
        protected SurfaceMatcher $surfaces,
        protected TenantRepository $tenants,
        protected TenantOriginGenerator $origins,
    ) {
    }

    /**
     * Resolve CORS configuration before route tenant resolution.
     *
     * @return array<string, mixed>
     */
    public function forHostRequest(Request $request): array
    {
        $surface = $this->surfaces->match($request->getHost());

        if ($surface?->isLandlord()) {
            return $this->forLandlord($request);
        }

        if ($surface !== null) {
            return $this->config->array('cors');
        }

        $domain = $this->tenants->findByHostname(rtrim($request->getHost(), '.'), $request);

        return $domain === null
            ? $this->config->array('cors')
            : $this->forTenant(
                $request,
                $domain->tenantKey,
                $this->roles->get($domain->role),
            );
    }

    /**
     * Resolve CORS configuration after route tenant resolution.
     *
     * @return array<string, mixed>
     */
    public function forResolvedRequest(
        Request $request,
        ResolutionOutcome $outcome,
    ): array {
        return $outcome->role->isLandlord()
            ? $this->forLandlord($request)
            : $this->forTenant(
                $request,
                $outcome->tenant->getTenantKey(),
                $outcome->role,
            );
    }

    /**
     * Resolve fail-closed tenant CORS configuration.
     *
     * @return array<string, mixed>
     */
    protected function forTenant(
        Request $request,
        string $tenantKey,
        DomainRole $targetRole,
    ): array {
        $origin = $request->headers->get('Origin');

        if (! is_string($origin)) {
            return $this->denied();
        }

        $originDomain = $this->resolveOriginDomain($origin, $request);

        if (
            $originDomain === null
            || $originDomain->tenantKey !== $tenantKey
            || ! $this->allows($originDomain->role, $targetRole->name)
        ) {
            return $this->denied();
        }

        $originRole = $this->roles->get($originDomain->role);

        if ($origin !== $this->origins->generate($originDomain->hostname, $originRole)) {
            return $this->denied();
        }

        return $this->withOrigins([$origin]);
    }

    /**
     * Resolve fail-closed landlord CORS configuration.
     *
     * @return array<string, mixed>
     */
    protected function forLandlord(Request $request): array
    {
        $origin = $request->headers->get('Origin');

        if (
            ! is_string($origin)
            || ! in_array(
                $origin,
                $this->config->array('tenancy.cors.landlord_origins'),
                true,
            )
        ) {
            return $this->denied();
        }

        return $this->withOrigins([$origin]);
    }

    /**
     * Resolve the serving tenant domain named by a serialized origin.
     */
    protected function resolveOriginDomain(string $origin, Request $request): ?DomainRecord
    {
        $scheme = parse_url($origin, PHP_URL_SCHEME);
        $hostname = parse_url($origin, PHP_URL_HOST);

        if (
            ! is_string($scheme)
            || ! in_array(strtolower($scheme), ['http', 'https'], true)
            || ! is_string($hostname)
            || $hostname === ''
        ) {
            return null;
        }

        $hostname = strtolower(rtrim($hostname, '.'));

        if ($this->surfaces->match($hostname) !== null) {
            return null;
        }

        return $this->tenants->findByHostname($hostname, $request);
    }

    /**
     * Determine whether a directional role pair is allowed.
     */
    protected function allows(string $originRole, string $targetRole): bool
    {
        foreach ($this->config->array('tenancy.cors.allowed_role_pairs') as $pair) {
            if (
                $pair['origin'] === $originRole
                && $pair['target'] === $targetRole
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return explicit deny CORS configuration.
     *
     * @return array<string, mixed>
     */
    protected function denied(): array
    {
        return $this->withOrigins([]);
    }

    /**
     * Return application CORS configuration with exact origins.
     *
     * @param list<string> $origins
     * @return array<string, mixed>
     */
    protected function withOrigins(array $origins): array
    {
        return [
            ...$this->config->array('cors'),
            'allowed_origins' => $origins,
            'allowed_origins_patterns' => [],
        ];
    }
}
