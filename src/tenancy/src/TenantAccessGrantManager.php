<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantAccessGrantException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;

class TenantAccessGrantManager
{
    /**
     * Create the tenant access-grant manager.
     */
    public function __construct(
        protected Repository $config,
        protected TenancyManager $tenancy,
        protected TenantAccessGrantRepository $repository,
    ) {
    }

    /**
     * Grant a global subject access to a tenant.
     */
    public function grant(
        Model $subject,
        TenantContract $tenant,
        ?string $grantType = null,
    ): TenantAccessGrant {
        $this->guardSubject($subject);

        return $this->forMutableTenant(
            $tenant,
            function () use ($subject, $tenant, $grantType): TenantAccessGrant {
                try {
                    return $this->newGrantModel()
                        ->getConnection()
                        ->transaction(function () use ($subject, $tenant, $grantType): TenantAccessGrant {
                            $existing = $this->findGrant(
                                $subject,
                                $tenant->getTenantKey(),
                                lock: true,
                            );

                            if ($existing !== null) {
                                if ($existing->is_active
                                    && $existing->grant_type === $grantType) {
                                    return $existing;
                                }

                                throw TenantAccessGrantException::alreadyExists();
                            }

                            $grant = $this->newGrantModel();
                            $grant->fill([
                                'tenant_id' => $tenant->getTenantKey(),
                                'subject_type' => $subject->getMorphClass(),
                                'subject_id' => (string) $subject->getKey(),
                                'grant_type' => $grantType,
                                'is_active' => true,
                            ]);

                            $grant->save();
                            $this->forgetPairAfterCommit(
                                $grant->tenant_id,
                                $subject,
                            );

                            return $grant;
                        });
                } catch (UniqueConstraintViolationException $exception) {
                    // The winner reread must happen before forTenant() restores
                    // the caller's frame, or its tenant scope may be absent or wrong.
                    $existing = $this->findGrant(
                        $subject,
                        $tenant->getTenantKey(),
                    );

                    if ($existing === null) {
                        throw $exception;
                    }

                    if ($existing->is_active
                        && $existing->grant_type === $grantType) {
                        return $existing;
                    }

                    throw TenantAccessGrantException::alreadyExists();
                }
            },
        );
    }

    /**
     * Revoke a subject's access to a tenant.
     */
    public function revoke(Model $subject, TenantContract $tenant): void
    {
        $this->guardSubject($subject);
        $this->forMutableTenant(
            $tenant,
            function () use ($subject, $tenant): void {
                $connection = $this->newGrantModel()->getConnection();

                $connection->transaction(function () use ($subject, $tenant): void {
                    $grant = $this->findGrant(
                        $subject,
                        $tenant->getTenantKey(),
                        lock: true,
                    );

                    if ($grant === null) {
                        $this->forgetPairAfterCommit(
                            $tenant->getTenantKey(),
                            $subject,
                        );

                        return;
                    }

                    $grant->delete();
                });
            },
        );
    }

    /**
     * Change a subject's platform grant type.
     */
    public function changeType(
        Model $subject,
        TenantContract $tenant,
        ?string $grantType,
    ): TenantAccessGrant {
        return $this->mutate(
            $subject,
            $tenant,
            function (TenantAccessGrant $grant) use ($grantType): TenantAccessGrant {
                $grant->grant_type = $grantType;
                $grant->save();

                return $grant;
            },
        );
    }

    /**
     * Activate a subject's access grant.
     */
    public function activate(
        Model $subject,
        TenantContract $tenant,
    ): TenantAccessGrant {
        return $this->mutate(
            $subject,
            $tenant,
            function (TenantAccessGrant $grant): TenantAccessGrant {
                $grant->is_active = true;
                $grant->save();

                return $grant;
            },
        );
    }

    /**
     * Deactivate a subject's access grant.
     */
    public function deactivate(
        Model $subject,
        TenantContract $tenant,
    ): TenantAccessGrant {
        return $this->mutate(
            $subject,
            $tenant,
            function (TenantAccessGrant $grant): TenantAccessGrant {
                $grant->is_active = false;
                $grant->save();

                return $grant;
            },
        );
    }

    /**
     * Revoke every grant for one global subject.
     */
    public function revokeAllForSubject(Model $subject): int
    {
        $this->guardSubject($subject);
        $lastId = null;
        $deleted = 0;

        return $this->tenancy->withoutTenantScope(
            function () use ($subject, &$lastId, &$deleted): int {
                while (true) {
                    $query = $this->newGrantModel()
                        ->newQuery()
                        ->where('subject_type', $subject->getMorphClass())
                        ->where('subject_id', (string) $subject->getKey());

                    if ($lastId !== null) {
                        $query->where('id', '>', $lastId);
                    }

                    $query->orderBy('id');
                    $query->limit(500);

                    $grants = $query->get();

                    if ($grants->isEmpty()) {
                        return $deleted;
                    }

                    $lastId = (string) $grants->last()->getKey();
                    $ids = $grants->modelKeys();
                    $deleted += (int) $this->newGrantModel()
                        ->newQuery()
                        ->whereKey($ids)
                        ->delete();

                    foreach ($grants as $grant) {
                        $this->forgetPairAfterCommit(
                            $grant->tenant_id,
                            $subject,
                        );
                    }
                }
            },
        );
    }

    /**
     * Run an ordinary grant mutation under its target tenant.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    protected function forMutableTenant(
        TenantContract $tenant,
        Closure $callback,
    ): mixed {
        $target = $tenant instanceof Tenant
            ? $tenant
            : $tenant->getTenantKey();

        return $this->tenancy->forTenant(
            $target,
            function () use ($callback): mixed {
                /** @var Tenant $tenant */
                $tenant = $this->tenancy->tenantOrFail();
                $status = $tenant->getTenantStatus();

                if (Tenant::isWriteFrozenState(
                    $status,
                    $tenant->imported_manifest_hash,
                )) {
                    if ($status === TenantStatus::Archived) {
                        throw TenantArchivedException::forWrite(
                            TenantAccessGrant::class,
                        );
                    }

                    throw TenantLifecycleException::importShellWrite(
                        TenantAccessGrant::class,
                    );
                }

                return $callback();
            },
        );
    }

    /**
     * Mutate one existing tenant-subject grant.
     *
     * @param Closure(TenantAccessGrant): TenantAccessGrant $callback
     */
    protected function mutate(
        Model $subject,
        TenantContract $tenant,
        Closure $callback,
    ): TenantAccessGrant {
        $this->guardSubject($subject);

        return $this->forMutableTenant(
            $tenant,
            function () use ($subject, $tenant, $callback): TenantAccessGrant {
                return $this->newGrantModel()
                    ->getConnection()
                    ->transaction(function () use ($subject, $tenant, $callback): TenantAccessGrant {
                        $grant = $this->findGrant(
                            $subject,
                            $tenant->getTenantKey(),
                            lock: true,
                        ) ?? throw TenantAccessGrantException::missing();

                        $grant = $callback($grant);
                        $this->forgetPairAfterCommit(
                            $grant->tenant_id,
                            $subject,
                        );

                        return $grant;
                    });
            },
        );
    }

    /**
     * Find one access grant under the target tenant scope.
     */
    protected function findGrant(
        Model $subject,
        string $tenantKey,
        bool $lock = false,
    ): ?TenantAccessGrant {
        $query = $this->newGrantModel()
            ->newQuery()
            ->where('tenant_id', $tenantKey)
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', (string) $subject->getKey());

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Reject subjects whose records are already tenant-owned.
     */
    protected function guardSubject(Model $subject): void
    {
        if (in_array(TenantScoped::class, class_uses_recursive($subject), true)) {
            throw TenantAccessGrantException::directlyOwned($subject::class);
        }
    }

    /**
     * Forget one committed grant-pair cache record.
     */
    protected function forgetPairAfterCommit(
        string $tenantKey,
        Model $subject,
    ): void {
        $this->newGrantModel()->getConnection()->afterCommit(
            fn () => $this->repository->forget($tenantKey, $subject),
        );
    }

    /**
     * Create an instance of the configured access-grant model.
     */
    protected function newGrantModel(): TenantAccessGrant
    {
        $class = $this->config->string('tenancy.access_grants.model');

        return new $class;
    }
}
