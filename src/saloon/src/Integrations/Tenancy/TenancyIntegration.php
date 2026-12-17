<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Integrations\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Integrations\Tenancy\Models\OAuthAccount;
use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenancyManager;
use LogicException;

class TenancyIntegration
{
    /**
     * Create the Saloon tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Register tenant ownership for connected OAuth accounts.
     *
     * Saloon retains the model and partition resolver for the worker lifetime.
     */
    #[BootOnly]
    public function register(): void
    {
        try {
            OAuthAccounts::resolvePartitionUsing('tenant_id', fn (): ?string => $this->tenancy->tenantKey());
        } catch (LogicException $exception) {
            throw MisconfigurationException::because(
                'Saloon account partitioning must be registered by tenancy before accounts are used. Remove competing OAuthAccounts::resolvePartitionUsing() calls and register TenancyServiceProvider before code that uses OAuth accounts.',
                $exception,
            );
        }

        if (OAuthAccounts::accountModel() === BaseOAuthAccount::class) {
            OAuthAccounts::useAccountModel(OAuthAccount::class);
        }
    }

    /**
     * Register booted validation for the Saloon tenancy integration.
     */
    public function boot(): void
    {
        $this->app->booted(fn () => $this->initialize());
    }

    /**
     * Validate the selected model and register its data policy.
     *
     * Registers a shared table policy on the worker-lifetime registrar.
     */
    #[BootOnly]
    public function initialize(): void
    {
        $model = OAuthAccounts::accountModel();

        if (! isset(class_uses_recursive($model)[TenantScoped::class])) {
            throw MisconfigurationException::because(
                "Saloon OAuth account model [{$model}] must use [" . TenantScoped::class . '] or extend [' . OAuthAccount::class . '].',
            );
        }

        $account = new $model;

        $this->app->make(TenantTablePolicyRegistrar::class)->register(self::class, new TenantTablePolicy(
            table: $account->getTable(),
            exportExcluded: true,
            purge: PurgeStrategy::ViaModel,
            purgeModel: $model,
            optional: true,
        ));
    }

    /**
     * Resolve the tenant response cache scope for a pending request.
     */
    public function resolveCacheScope(PendingRequest $pendingRequest): ?string
    {
        if ($pendingRequest->sharesCacheAcrossTenants()) {
            return null;
        }

        return $this->tenancy->tenantKey();
    }
}
