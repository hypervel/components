<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Permission\Models\Permission;

/**
 * @property string $tenant_id
 */
class TenancyPermission extends Permission
{
    use HasUuids;
}
