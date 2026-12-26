<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Events\ModelsPruned;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use LogicException;

trait MassPrunable
{
    /**
     * Prune all prunable models in the database.
     */
    public function pruneAll(int $chunkSize = 1000): int
    {
        $softDeletable = static::isSoftDeletable();

        $query = tap($this->prunable(), function (Builder $query) use ($chunkSize, $softDeletable): void {
            $query->when($softDeletable, fn (Builder $query): Builder => $query->withTrashed())
                ->when(! $query->getQuery()->limit, fn (Builder $query): Builder => $query->limit($chunkSize));
        });

        $total = 0;
        $events = null;

        do {
            $batch = $query;

            if ($query->getQuery()->getGrammar() instanceof MySqlGrammar) {
                $batch = $softDeletable
                    ? $query->applyForceDeleteScopes()
                    : $query->applyScopes()->withoutGlobalScopes();
                $base = $batch->getQuery();

                // MySQL cannot limit a joined delete. Select its keys in the original order instead.
                if ($base->joins) {
                    $model = $batch->getModel();
                    $key = $base->writeKey ?? ($model->hasPrimaryKey() ? $model->getKeyName() : null)
                        ?? throw new LogicException('Call identifiedBy() in prunable() to identify rows for joined pruning on [' . static::class . '].');
                    $qualifiedKey = $batch->qualifyColumn($key);
                    $ids = (clone $base)->select($qualifiedKey)->useWritePdo()->pluck($qualifiedKey);

                    if ($ids->isEmpty()) {
                        break;
                    }

                    $write = $base->cloneWithout(['wheres'])->cloneWithoutBindings(['where'])
                        ->addNestedWhereQuery($base)->reorder()->limit(null)->offset(null);

                    $batch = (clone $batch)->setQuery($write)->whereIn($qualifiedKey, $ids);
                }
            }

            $total += $count = $softDeletable
                ? $batch->forceDelete()
                : $batch->delete();

            if ($count > 0) {
                $events ??= app(Dispatcher::class);

                if ($events->hasListeners(ModelsPruned::class)) {
                    $events->dispatch(new ModelsPruned(static::class, $total));
                }
            }
        } while ($count > 0);

        return $total;
    }

    /**
     * Get the prunable model query.
     *
     * @return Builder<static>
     *
     * @throws LogicException
     */
    public function prunable(): Builder
    {
        throw new LogicException('Please implement the prunable method on your model.');
    }
}
