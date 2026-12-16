<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\AuthCode as OidcAuthCode;
use Hypervel\Oidc\Client as OidcClient;
use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\DeviceCode as OidcDeviceCode;
use Hypervel\Oidc\Integrations\Tenancy\Concerns\TenantBoundOidcClientSession;
use Hypervel\Oidc\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantAuthCode;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantClient;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantClientSession;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantDeviceCode;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantRefreshToken;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantRefreshTokenFamily;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Oidc\Oidc;
use Hypervel\Oidc\RefreshToken as OidcRefreshToken;
use Hypervel\Oidc\RefreshTokenFamily as OidcRefreshTokenFamily;
use Hypervel\Oidc\Token as OidcToken;
use Hypervel\Passport\AuthCode as PassportAuthCode;
use Hypervel\Passport\Client as PassportClient;
use Hypervel\Passport\DeviceCode as PassportDeviceCode;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient as PassportSharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantAuthCode as PassportTenantAuthCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantClient as PassportTenantClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantDeviceCode as PassportTenantDeviceCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshToken as PassportTenantRefreshToken;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshTokenFamily as PassportTenantRefreshTokenFamily;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken as PassportTenantToken;
use Hypervel\Passport\Passport;
use Hypervel\Passport\RefreshToken as PassportRefreshToken;
use Hypervel\Passport\RefreshTokenFamily as PassportRefreshTokenFamily;
use Hypervel\Passport\Token as PassportToken;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function in_array;

class TenancyIntegration
{
    /**
     * Create the OIDC tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenantTablePolicyRegistrar $tablePolicies,
    ) {
    }

    /**
     * Select combined stock OIDC tenant models where the application has not supplied custom models.
     */
    #[BootOnly]
    public static function selectDefaultModels(Repository $config): void
    {
        if (in_array(Passport::clientModel(), [
            PassportClient::class,
            OidcClient::class,
            PassportTenantClient::class,
            PassportSharedClient::class,
        ], true)) {
            Passport::useClientModel(
                $config->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Tenant
                    ? TenantClient::class
                    : SharedClient::class,
            );
        }

        if (in_array(Passport::authCodeModel(), [
            PassportAuthCode::class,
            OidcAuthCode::class,
            PassportTenantAuthCode::class,
        ], true)) {
            Passport::useAuthCodeModel(TenantAuthCode::class);
        }

        if (in_array(Passport::deviceCodeModel(), [
            PassportDeviceCode::class,
            OidcDeviceCode::class,
            PassportTenantDeviceCode::class,
        ], true)) {
            Passport::useDeviceCodeModel(TenantDeviceCode::class);
        }

        if (in_array(Passport::tokenModel(), [
            PassportToken::class,
            OidcToken::class,
            PassportTenantToken::class,
        ], true)) {
            Passport::useTokenModel(TenantToken::class);
        }

        if (in_array(Passport::refreshTokenModel(), [
            PassportRefreshToken::class,
            OidcRefreshToken::class,
            PassportTenantRefreshToken::class,
        ], true)) {
            Passport::useRefreshTokenModel(TenantRefreshToken::class);
        }

        if (in_array(Passport::refreshTokenFamilyModel(), [
            PassportRefreshTokenFamily::class,
            OidcRefreshTokenFamily::class,
            PassportTenantRefreshTokenFamily::class,
        ], true)) {
            Passport::useRefreshTokenFamilyModel(TenantRefreshTokenFamily::class);
        }

        if (Oidc::clientSessionModel() === ClientSession::class) {
            Oidc::useClientSessionModel(TenantClientSession::class);
        }
    }

    /**
     * Register booted OIDC tenancy validation and table policies.
     */
    #[BootOnly]
    public function boot(): void
    {
        $this->app->booted(fn () => $this->initialize());
    }

    /**
     * Validate participation ownership and register table policies after application models are configured.
     */
    #[BootOnly]
    public function initialize(): void
    {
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
