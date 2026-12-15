<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Attributes\Fillable;
use Hypervel\Database\Eloquent\Attributes\WithoutTimestamps;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $target_tenant_id
 * @property array<string, int> $table_stats
 * @property list<string> $completed_cleaners
 * @property ?CarbonInterface $completed_at
 */
#[WithoutTimestamps]
#[Fillable(['id', 'target_tenant_id', 'table_stats', 'completed_cleaners', 'completed_at'])]
class TenantPurgeRecord extends Model
{
    use HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'table_stats' => 'array',
            'completed_cleaners' => 'array',
            'completed_at' => 'datetime',
        ];
    }
}
