<?php

declare(strict_types=1);

namespace Hypervel\Database\Query;

use Closure;

/**
 * Eloquent can alias an outer table after a correlated subquery has been compiled.
 *
 * @internal
 * @extends Expression<string>
 */
class SubqueryExpression extends Expression
{
    /**
     * Keep the compiled SQL and the query that produced it.
     */
    public function __construct(
        private Builder $query,
        private string $prefix = '',
        private string $suffix = '',
    ) {
        parent::__construct($prefix . $query->toSql() . $suffix);
    }

    /**
     * Recompile the expression if the callback replaces its query.
     *
     * @param Closure(Builder): Builder $callback
     */
    public function mapQuery(Closure $callback): self
    {
        $query = $callback($this->query);

        return $query === $this->query ? $this : new self($query, $this->prefix, $this->suffix);
    }
}
