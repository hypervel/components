<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Permission\Models\Role;

/**
 * @property string $tenant_id
 * @property ?string $team_id
 */
class TenancyRole extends Role
{
    use HasUuids;
}
