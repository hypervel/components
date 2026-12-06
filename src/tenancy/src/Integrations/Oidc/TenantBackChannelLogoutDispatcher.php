<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Oidc;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Oidc\BackChannelLogoutDispatcher;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\Jobs\SendBackChannelLogout as OidcLogout;
use Hypervel\Tenancy\Integrations\Oidc\Jobs\SendBackChannelLogout;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;

class TenantBackChannelLogoutDispatcher extends BackChannelLogoutDispatcher
{
    /**
     * Create the tenant back-channel logout dispatcher.
     */
    public function __construct(Dispatcher $bus, Repository $config, protected TenancyManager $tenancy)
    {
        parent::__construct($bus, $config);
    }

    /**
     * Restore the recorded owner while the queue serializes its normal tenant context.
     */
    public function dispatch(ClientSession $session): void
    {
        /** @var Tenant $tenant */
        $tenant = $session->getRelationValue('tenant');
        $this->tenancy->forTenant($tenant, function () use ($session): void {
            parent::dispatch($session);
        });
    }

    /**
     * Require restored tenant context before signing and delivering the notification.
     */
    protected function makeJob(ClientSession $session, string $url): OidcLogout
    {
        return new SendBackChannelLogout($session->issuer, $session->audience, $session->subject, $session->sid, $url);
    }
}
