<?php

declare(strict_types=1);

namespace Hypervel\Passkeys\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\TenantConnectionCompatibility;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;

use function array_values;
use function implode;
use function is_array;
use function is_string;
use function is_subclass_of;

class TenantPasskeyPurger implements TenantExternalStateCleaner
{
    /**
     * Create the tenant passkey cleaner.
     */
    public function __construct(
        protected Repository $config,
        protected TenantConnectionCompatibility $connections,
    ) {
    }

    /**
     * Validate the cleaner's configuration without changing external state.
     */
    public function validate(): void
    {
        if ($this->tenantScopedPasskeyOwnerClasses() === []) {
            return;
        }

        $passkeyModel = Passkeys::passkeyModel();

        /** @var Passkey $passkey */
        $passkey = new $passkeyModel;
        $connection = $passkey->getConnectionName() ?? $this->config->string('database.default');
        $errors = $this->connections->errors('passkeys', $connection);

        if ($errors !== []) {
            throw MisconfigurationException::because(implode(' ', $errors));
        }
    }

    /**
     * Remove passkeys belonging to this tenant's tenant-scoped owner models.
     */
    public function clean(Model&Tenant $tenant): TenantExternalStateCleanupResult
    {
        $ownerClasses = $this->tenantScopedPasskeyOwnerClasses();

        if ($ownerClasses === []) {
            return TenantExternalStateCleanupResult::complete();
        }

        $passkeyModel = Passkeys::passkeyModel();

        /** @var Passkey $passkey */
        $passkey = new $passkeyModel;

        if (! $passkey->getConnection()->getSchemaBuilder()->hasTable($passkey->getTable())) {
            return TenantExternalStateCleanupResult::complete();
        }

        $passkeyTable = $passkey->getTable();
        $passkeyKey = $passkey->getKeyName();
        $chunkSize = $this->config->integer('tenancy.data_operations.chunk_size');
        $remainingChunks = $this->config->integer('tenancy.data_operations.chunks_per_delivery');
        $tenantKey = $tenant->getTenantKey();

        foreach ($ownerClasses as $ownerClass) {
            /** @var Model $owner */
            $owner = new $ownerClass;
            $ownerTable = $owner->getTable();
            $ownerKeyName = $owner->getKeyName();
            $morphClass = $owner->getMorphClass();

            while (true) {
                $passkeyIds = $owner->getConnection()
                    ->table($passkeyTable)
                    ->useWritePdo()
                    ->join($ownerTable, "{$passkeyTable}.user_id", '=', "{$ownerTable}.{$ownerKeyName}")
                    ->where("{$ownerTable}.tenant_id", $tenantKey)
                    ->where("{$passkeyTable}.user_type", $morphClass)
                    ->limit($chunkSize)
                    ->pluck("{$passkeyTable}.{$passkeyKey}")
                    ->all();

                if ($passkeyIds === []) {
                    break;
                }

                $passkeyModel::query()
                    ->whereKey($passkeyIds)
                    ->delete();

                if (--$remainingChunks === 0) {
                    return TenantExternalStateCleanupResult::incomplete();
                }
            }
        }

        return TenantExternalStateCleanupResult::complete();
    }

    /**
     * Collect distinct configured auth provider models that are both tenant-scoped and passkey owners.
     *
     * @return list<class-string<Model&PasskeyUser>>
     */
    protected function tenantScopedPasskeyOwnerClasses(): array
    {
        $classes = [];

        foreach ($this->config->array('auth.providers', []) as $provider) {
            if (! is_array($provider)) {
                continue;
            }

            $model = $provider['model'] ?? null;

            if (
                ! is_string($model)
                || isset($classes[$model])
                || ! is_subclass_of($model, Model::class)
                || ! is_subclass_of($model, PasskeyUser::class)
                || ! isset(class_uses_recursive($model)[TenantScoped::class])
            ) {
                continue;
            }

            /** @var class-string<Model&PasskeyUser> $model */
            $classes[$model] = $model;
        }

        return array_values($classes);
    }
}
