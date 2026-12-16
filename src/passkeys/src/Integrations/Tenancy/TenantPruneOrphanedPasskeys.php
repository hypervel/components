<?php

declare(strict_types=1);

namespace Hypervel\Passkeys\Integrations\Tenancy;

use Hypervel\Passkeys\Actions\PruneOrphanedPasskeys;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\TenancyManager;

class TenantPruneOrphanedPasskeys extends PruneOrphanedPasskeys
{
    /**
     * Create the tenant-aware orphaned passkey pruner.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Prune orphaned passkeys centrally while bypassing tenant scoping.
     *
     * @param null|callable(string): void $warn
     * @return array<string, int>
     */
    public function __invoke(bool $dryRun = false, int $chunkSize = 1000, ?callable $warn = null): array
    {
        if ($this->tenancy->hasTenant()) {
            throw new TenancyException(
                'Orphaned passkey pruning must run centrally without an active tenant.',
            );
        }

        return $this->tenancy->withoutTenantScope(
            fn (): array => parent::__invoke($dryRun, $chunkSize, $warn),
        );
    }
}
