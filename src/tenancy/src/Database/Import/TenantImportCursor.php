<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Import;

use Hypervel\Tenancy\Enums\TenantImportStage;

final readonly class TenantImportCursor
{
    /**
     * Create a tenant-import cursor.
     *
     * @param list<string> $seenPlatformDomainKeys
     * @param list<string> $projectedPrimaryRoleSlots
     * @param array<string, int> $purgeStats
     * @param array<string, int> $skippedRows the archive rows the destination did not keep, by table
     */
    public function __construct(
        public TenantImportStage $stage = TenantImportStage::Preflight,
        public int $index = 0,
        public int $nextObject = 1,
        public array $seenPlatformDomainKeys = [],
        public array $projectedPrimaryRoleSlots = [],
        public ?string $expectedStaleManifestHash = null,
        public array $purgeStats = [],
        public bool $discardInitial = true,
        public array $skippedRows = [],
    ) {
    }
}
