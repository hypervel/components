<?php

declare(strict_types=1);

namespace Hypervel\Types\Tenancy\NestedSet;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Integrations\NestedSet\Concerns\TenantScopedNode;

use function PHPStan\Testing\assertType;

/**
 * Keep the tenant tree builder rather than the plain tenant-scoped builder.
 */
function test(): void
{
    assertType('Hypervel\Tenancy\Integrations\NestedSet\TenantNestedSetBuilder<Hypervel\Types\Tenancy\NestedSet\Category>', Category::query());
    assertType('Hypervel\Tenancy\Integrations\NestedSet\TenantNestedSetBuilder<Hypervel\Types\Tenancy\NestedSet\Category>', Category::scoped([]));
    assertType('Hypervel\Tenancy\Integrations\NestedSet\TenantNestedSetBuilder<Hypervel\Types\Tenancy\NestedSet\Category>', Category::whereIsRoot());
    assertType('Hypervel\Types\Tenancy\NestedSet\Category|null', Category::query()->root());
}

class Category extends Model
{
    use TenantScopedNode;
}
