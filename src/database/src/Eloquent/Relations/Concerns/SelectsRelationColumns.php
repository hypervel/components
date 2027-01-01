<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;

/**
 * @template TRelatedModel of Model
 */
trait SelectsRelationColumns
{
    /**
     * @param Builder<TRelatedModel> $builder
     * @param array<int, Expression|string> $columns
     * @return array<int, TRelatedModel>
     */
    private function getRelationModels(Builder $builder, array $columns): array
    {
        $selected = $builder->getQuery()->columns;

        if ($selected === null) {
            return $builder->getModels($this->shouldSelect($columns));
        }

        if ($builder === $this->query) {
            $builder = clone $builder;
        }

        return $builder->addSelect($this->shouldSelect($selected ? [] : $columns))->getModels();
    }

    /**
     * @param array<int, Expression|string> $columns
     * @return Builder<TRelatedModel>
     */
    protected function prepareQueryBuilder(array $columns = ['*']): Builder
    {
        // Each page applies its own scopes. Append the matching keys after any scope that replaces the selection.
        return (clone $this->query)->withGlobalScope(__METHOD__, function (Builder $builder) use ($columns): void {
            $builder->addSelect($this->shouldSelect($builder->getQuery()->columns ? [] : $columns));
        });
    }
}
