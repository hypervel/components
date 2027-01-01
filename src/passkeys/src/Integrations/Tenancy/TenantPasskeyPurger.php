<?php

declare(strict_types=1);

namespace Hypervel\Passkeys\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\ResumableTenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;

use function array_key_last;
use function array_map;
use function array_values;
use function count;
use function is_array;
use function is_string;
use function is_subclass_of;

class TenantPasskeyPurger implements ResumableTenantExternalStateCleaner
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
     * Remove passkeys belonging to this tenant's tenant-scoped owner models in bounded chunks.
     *
     * @param array<string, mixed> $cursor
     */
    public function clean(Model&Tenant $tenant, array $cursor = []): TenantExternalStateCleanupResult
    {
        $ownerClasses = $this->tenantScopedPasskeyOwnerClasses();

        if ($ownerClasses === []) {
            return TenantExternalStateCleanupResult::complete();
        }

        $passkeyModel = Passkeys::passkeyModel();

        /** @var Passkey $passkey */
        $passkey = new $passkeyModel;
        $passkeyConnection = $passkey->getConnection();
        ConnectionName::requireWritable($passkeyConnection->getNameWithReadWriteType());
        $passkeyTable = $passkey->getTable();

        if (! $passkeyConnection->getSchemaBuilder()->hasTable($passkeyTable)) {
            return TenantExternalStateCleanupResult::complete();
        }

        $chunkSize = $this->config->integer('tenancy.data_operations.chunk_size');
        $remainingChunks = $this->config->integer('tenancy.data_operations.chunks_per_delivery');
        $tenantKey = $tenant->getTenantKey();

        // Owners stay present until every cleaner finishes and may live on a different connection than passkeys.
        foreach ($ownerClasses as $ownerClass) {
            if (($cursor[$ownerClass] ?? null) === true) {
                continue;
            }

            /** @var null|int|string $lastKey */
            $lastKey = $cursor[$ownerClass] ?? null;

            /** @var Model $owner */
            $owner = new $ownerClass;
            $ownerConnection = $owner->getConnection();
            $ownerTable = $owner->getTable();
            $ownerKeyName = $owner->getKeyName();
            $morphClass = $owner->getMorphClass();
            $hasKeyCast = ! $owner->getIncrementing() && $owner->hasCast($ownerKeyName);

            while ($remainingChunks > 0) {
                $ownerIds = $ownerConnection
                    ->table($ownerTable)
                    ->requireWriter()
                    ->where('tenant_id', $tenantKey)
                    ->forPageAfterId($chunkSize, $owner->encodeBinaryAttributeForDatabase($ownerKeyName, $lastKey), $ownerKeyName)
                    ->pluck($ownerKeyName)
                    ->all();

                if ($ownerIds === []) {
                    $cursor[$ownerClass] = true;

                    break;
                }

                // The passkey relation and the JSON cursor both use the public owner key.
                if ($hasKeyCast) {
                    $ownerIds = array_map(
                        static fn (mixed $key) => $owner->setRawAttributes([$ownerKeyName => $key])->getKey(),
                        $ownerIds,
                    );
                }

                $passkeyConnection
                    ->table($passkeyTable)
                    ->where('user_type', $morphClass)
                    ->whereIn('user_id', $ownerIds)
                    ->delete();

                /** @var int|string $lastKey */
                $lastKey = $ownerIds[array_key_last($ownerIds)];
                $cursor[$ownerClass] = $lastKey;
                --$remainingChunks;

                if (count($ownerIds) < $chunkSize) {
                    $cursor[$ownerClass] = true;

                    break;
                }
            }

            if (($cursor[$ownerClass] ?? null) !== true) {
                return TenantExternalStateCleanupResult::incomplete($cursor);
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
