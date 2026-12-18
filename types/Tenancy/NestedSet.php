<?php

declare(strict_types=1);

namespace Hypervel\Types\Tenancy\NestedSet;

use Hypervel\Database\Eloquent\Model;
use Hypervel\NestedSet\Integrations\Tenancy\Concerns\TenantScopedNode;

use function PHPStan\Testing\assertType;

/**
 * Keep the tenant tree builder rather than the plain tenant-scoped builder.
 */
function test(): void
{
    assertType('Hypervel\NestedSet\Integrations\Tenancy\TenantNestedSetBuilder<Hypervel\Types\Tenancy\NestedSet\Category>', Category::query());
    assertType('Hypervel\NestedSet\Integrations\Tenancy\TenantNestedSetBuilder<Hypervel\Types\Tenancy\NestedSet\Category>', Category::scoped([]));
    assertType('Hypervel\NestedSet\Integrations\Tenancy\TenantNestedSetBuilder<Hypervel\Types\Tenancy\NestedSet\Category>', Category::whereIsRoot());
    assertType('Hypervel\Types\Tenancy\NestedSet\Category|null', Category::query()->root());
}

class Category extends Model
{
    use TenantScopedNode;
}
