<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Saloon;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Saloon\OAuthAccount as BaseOAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Saloon\Models\OAuthAccount;
use Hypervel\Tenancy\TenancyManager;
use LogicException;

use function class_exists;

class SaloonIntegration
{
    /**
     * Create the Saloon integration.
     */
    public function __construct(
        protected Application $app,
        protected TenancyManager $tenancy,
        protected TenantTablePolicyRegistrar $tablePolicies,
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
        if (! class_exists(OAuthAccounts::class)) {
            return;
        }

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
     * Validate the selected model and register its data policy.
     */
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(SaloonServiceProvider::class)) {
            return;
        }

        $model = OAuthAccounts::accountModel();

        if (! isset(class_uses_recursive($model)[TenantScoped::class])) {
            throw MisconfigurationException::because(
                "Saloon OAuth account model [{$model}] must use [" . TenantScoped::class . '] or extend [' . OAuthAccount::class . '].',
            );
        }

        $account = new $model;

        $this->tablePolicies->register(self::class, new TenantTablePolicy(
            table: $account->getTable(),
            exportExcluded: true,
            purge: PurgeStrategy::ViaModel,
            purgeModel: $model,
            optional: true,
        ));
    }
}
