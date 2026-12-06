<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Enums\PurgeStrategy;

final readonly class TenantTablePolicy
{
    /**
     * Create a tenant table policy.
     *
     * @param bool $tenantForeignKeyExempt Whether the table may skip the foreign key that ties each row to its tenant. Use it only for append-heavy tables whose writes are protected from tenant archive and purge another way.
     * @param null|list<string> $portableKey
     * @param null|class-string<TenantTableTransformer> $transformer
     * @param null|string $archiveName stable projection name written to archives when the transformer class has moved
     * @param null|class-string<Model> $purgeModel
     */
    public function __construct(
        public string $table,
        public bool $rlsExempt = false,
        public bool $tenantForeignKeyExempt = false,
        public bool $exportExcluded = false,
        public ?array $portableKey = null,
        public ?string $transformer = null,
        public PurgeStrategy $purge = PurgeStrategy::Raw,
        public ?string $purgeModel = null,
        public bool $optional = false,
        public ?string $archiveName = null,
    ) {
    }
}
