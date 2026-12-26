<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Contracts\TenantResolver;
use Hypervel\Tenancy\Events\UntrustedTenantHeaderAttempt;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

use function count;

class HeaderResolver implements TenantResolver
{
    /**
     * Create the header tenant resolver.
     */
    public function __construct(
        protected Repository $config,
        protected TenantHeaderTrust $trust,
        protected TenantRepository $repository,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Resolve a trusted tenant UUID header.
     */
    public function resolve(Request $request): ResolverResult
    {
        $header = $this->config->string(
            'tenancy.resolvers.header.name',
        );
        $values = $request->headers->all($header);

        if ($values === []) {
            return ResolverResult::notApplicable();
        }

        /** @var string $tenantKey A received header has a string value. */
        $tenantKey = $values[0];

        if (
            count($values) !== 1
            || ! Tenant::isCanonicalKey($tenantKey)
            || $tenantKey === Tenant::LANDLORD_KEY
        ) {
            return ResolverResult::invalid();
        }

        if (! $this->trust->trusts($request, $tenantKey)) {
            $this->events->dispatch(
                new UntrustedTenantHeaderAttempt($tenantKey),
            );

            return ResolverResult::invalid();
        }

        $tenant = $this->repository->findByKey($tenantKey);

        if ($tenant === null || ! $tenant->isActive()) {
            return ResolverResult::invalid();
        }

        return ResolverResult::resolved($tenant);
    }
}
