<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Hypervel\ClickHouse\Query\Concerns\PreservesBindings;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\JoinClause as BaseJoinClause;

class JoinClause extends BaseJoinClause implements Transient
{
    use PreservesBindings;

    /**
     * Create a nested join that preserves composite parameter values.
     */
    protected function newJoinClause(QueryBuilder $parentQuery, string $type, ExpressionContract|string $table): self
    {
        return new self($parentQuery, $type, $table);
    }
}
