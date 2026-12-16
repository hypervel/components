<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Oidc;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\BackChannelLogoutDispatcher;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Oidc;
use Hypervel\Oidc\OidcServiceProvider;
use Hypervel\Oidc\UserResolver;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Passport\Passport;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Oidc\Concerns\TenantBoundOidcClientSession;

use function class_exists;

class OidcIntegration
{
    /**
     * Create the optional identity integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenantTablePolicyRegistrar $tablePolicies,
    ) {
    }

    /**
     * Install tenant bindings before provider boot resolves identity services.
     */
    public function register(): void
    {
        if (! class_exists(OidcServiceProvider::class)) {
            return;
        }

        $this->app->singleton(OidcSettingsResolver::class, TenantOidcSettingsResolver::class);
        $this->app->singleton(UserResolver::class, TenantUserResolver::class);
        $this->app->singleton(ClientSessionRepository::class, TenantClientSessionRepository::class);
        $this->app->singleton(BackChannelLogoutDispatcher::class, TenantBackChannelLogoutDispatcher::class);
    }

    /**
     * Validate participation ownership after application models are configured.
     */
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(OidcServiceProvider::class)) {
            return;
        }

        $model = Oidc::clientSession();
        $traits = class_uses_recursive($model);

        if (! $model instanceof HasTenantAccess || ! isset($traits[TenantBoundOidcClientSession::class])
            || isset($traits[TenantScoped::class])) {
            throw MisconfigurationException::because('OIDC client session model [' . $model::class
                . '] must implement HasTenantAccess and use TenantBoundOidcClientSession without ordinary TenantScoped.');
        }

        $default = $this->config->string('database.default');

        if (($model->getConnectionName() ?? $default) !== $default) {
            throw MisconfigurationException::because('OIDC client sessions must use database.default for tenant ownership and atomic credential issuance.');
        }

        $this->tablePolicies->register(self::class, new TenantTablePolicy(
            table: $model->getTable(),
            rlsExempt: true,
            exportExcluded: true,
            purge: PurgeStrategy::Raw,
        ));

        if ($this->config->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Shared) {
            $client = Passport::client();

            $this->tablePolicies->registerGlobalReference(
                self::class,
                [
                    'table' => $model->getTable(),
                    'columns' => ['client_id'],
                    'foreign_table' => $client->getTable(),
                    'foreign_columns' => [$client->getKeyName()],
                ],
                optional: true,
            );
        }
    }
}
