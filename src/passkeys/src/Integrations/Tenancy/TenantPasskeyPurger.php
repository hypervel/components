<?php

declare(strict_types=1);

namespace Hypervel\Passkeys\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Support\Collection;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;

use function array_values;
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
    ) {
    }

    /**
     * Validate the cleaner's configuration without changing external state.
     */
    public function validate(): void
    {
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
        $passkeyConnection = $passkey->getConnection();
        $passkeyTable = $passkey->getTable();

        if (! $passkeyConnection->getSchemaBuilder()->hasTable($passkeyTable)) {
            return TenantExternalStateCleanupResult::complete();
        }

        $chunkSize = $this->config->integer('tenancy.data_operations.chunk_size');
        $tenantKey = $tenant->getTenantKey();

        // Cleaners have no cursor, and selecting through a join would compare passkeys.user_id
        // with owner keys of another storage type in mixed-key layouts.
        foreach ($ownerClasses as $ownerClass) {
            /** @var Model $owner */
            $owner = new $ownerClass;
            $ownerKeyName = $owner->getKeyName();
            $morphClass = $owner->getMorphClass();

            $owner->getConnection()
                ->table($owner->getTable())
                ->useWritePdo()
                ->where('tenant_id', $tenantKey)
                ->select([$ownerKeyName])
                ->chunkById($chunkSize, static function (Collection $owners) use ($passkeyConnection, $passkeyTable, $morphClass, $ownerKeyName): void {
                    // Bind owner keys as strings so MySQL/MariaDB compare a string user_id column exactly rather than as doubles.
                    $ownerIds = $owners
                        ->pluck($ownerKeyName)
                        ->map(static fn (mixed $ownerId): string => (string) $ownerId)
                        ->all();

                    $passkeyConnection
                        ->table($passkeyTable)
                        ->where('user_type', $morphClass)
                        ->whereIn('user_id', $ownerIds)
                        ->delete();
                }, $ownerKeyName);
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
