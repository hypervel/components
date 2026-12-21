<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Integrations\Tenancy;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Oidc\BackChannelLogoutDispatcher;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Tenancy\TenancyManager;

class TenantClientSessionRepository extends ClientSessionRepository
{
    /**
     * Create the tenant client session repository.
     */
    public function __construct(BackChannelLogoutDispatcher $logout, protected TenancyManager $tenancy)
    {
        parent::__construct($logout);
    }

    /**
     * End the selected sessions across tenants, loading their owners with each batch.
     *
     * @param Builder<ClientSession> $query
     */
    protected function end(Builder $query): int
    {
        // The parent supplies browser/user ownership or an expiry predicate before reaching this boundary.
        // @phpstan-ignore hypervel.relationExistence (TenancyIntegration validates that the configured model uses TenantBoundOidcClientSession, which supplies this relation.)
        return $this->tenancy->withoutTenantScope(fn (): int => parent::end($query->with('tenant')));
    }
}
