<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

/**
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
class SoftDeletingScope implements Scope
{
    /**
     * All of the extensions to be added to the builder.
     *
     * @var string[]
     */
    protected array $extensions = ['Restore', 'RestoreOrCreate', 'CreateOrRestore', 'WithTrashed', 'WithoutTrashed', 'OnlyTrashed'];

    /**
     * Apply the scope to a given Eloquent query builder.
     *
     * @param Builder<TModel> $builder
     * @param TModel $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($builder->qualifyColumn($model->getQualifiedDeletedAtColumn()));
    }

    /**
     * Extend the query builder with the needed functions.
     *
     * @param Builder<*> $builder
     */
    public function extend(Builder $builder): void
    {
        foreach ($this->extensions as $extension) {
            $this->{"add{$extension}"}($builder);
        }

        $builder->onDelete(function (Builder $builder) {
            $builder = $builder->applyScopes()->withoutGlobalScopes();
            $column = $this->getDeletedAtColumn($builder);

            return $builder->update([
                $column => $builder->getModel()->freshTimestampString(),
            ]);
        });
    }

    /**
     * Get the "deleted at" column for the builder.
     *
     * @param Builder<*> $builder
     */
    protected function getDeletedAtColumn(Builder $builder): string
    {
        // Scopes may add joins or aliases, so callers pass the scope-prepared builder.
        if ((array) $builder->getQuery()->joins !== []) {
            return $builder->qualifyColumn($builder->getModel()->getQualifiedDeletedAtColumn());
        }

        return $builder->getModel()->getDeletedAtColumn();
    }

    /**
     * Add the restore extension to the builder.
     *
     * @param Builder<*> $builder
     */
    protected function addRestore(Builder $builder): void
    {
        $builder->macro('restore', function (Builder $builder) {
            $builder->withTrashed();
            $builder = $builder->applyScopes()->withoutGlobalScopes();

            return $builder->update([$this->getDeletedAtColumn($builder) => null]);
        });
    }

    /**
     * Add the restore-or-create extension to the builder.
     *
     * @param Builder<*> $builder
     */
    protected function addRestoreOrCreate(Builder $builder): void
    {
        $builder->macro('restoreOrCreate', function (Builder $builder, array $attributes = [], array $values = []) {
            $builder->withTrashed();

            return tap($builder->firstOrCreate($attributes, $values), function ($instance) {
                if ($instance->exists) {
                    $instance->restore();
                }
            });
        });
    }

    /**
     * Add the create-or-restore extension to the builder.
     *
     * @param Builder<*> $builder
     */
    protected function addCreateOrRestore(Builder $builder): void
    {
        $builder->macro('createOrRestore', function (Builder $builder, array $attributes = [], array $values = []) {
            $builder->withTrashed();

            return tap($builder->createOrFirst($attributes, $values), function ($instance) {
                if ($instance->exists) {
                    $instance->restore();
                }
            });
        });
    }

    /**
     * Add the with-trashed extension to the builder.
     *
     * @param Builder<*> $builder
     */
    protected function addWithTrashed(Builder $builder): void
    {
        $builder->macro('withTrashed', function (Builder $builder, bool $withTrashed = true) {
            if (! $withTrashed) {
                return $builder->withoutTrashed();
            }

            return $builder->withoutGlobalScope($this);
        });
    }

    /**
     * Add the without-trashed extension to the builder.
     *
     * @param Builder<*> $builder
     */
    protected function addWithoutTrashed(Builder $builder): void
    {
        $builder->macro('withoutTrashed', function (Builder $builder) {
            $model = $builder->getModel();

            $builder->withoutGlobalScope($this)->whereNull(
                $builder->qualifyColumn($model->getQualifiedDeletedAtColumn())
            );

            return $builder;
        });
    }

    /**
     * Add the only-trashed extension to the builder.
     *
     * @param Builder<*> $builder
     */
    protected function addOnlyTrashed(Builder $builder): void
    {
        $builder->macro('onlyTrashed', function (Builder $builder) {
            $model = $builder->getModel();

            $builder->withoutGlobalScope($this)->whereNotNull(
                $builder->qualifyColumn($model->getQualifiedDeletedAtColumn())
            );

            return $builder;
        });
    }
}
