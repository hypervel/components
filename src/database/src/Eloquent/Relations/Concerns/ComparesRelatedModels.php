<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use Hypervel\Contracts\Database\Eloquent\SupportsPartialRelations;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;

use function is_null;

trait ComparesRelatedModels
{
    /**
     * Determine if the model is the related instance of the relationship.
     */
    public function is(?Model $model): bool
    {
        $match = ! is_null($model)
            && $this->related->getTable() === $model->getTable()
            && ConnectionName::withoutWriteType($this->related->getConnectionName()) === ConnectionName::withoutWriteType($model->getConnectionName())
            && $this->compareKeys($this->getParentKey(), $this->getRelatedKeyFrom($model));

        if ($match && $this instanceof SupportsPartialRelations && $this->isOneOfMany()) {
            return (clone $this->query)
                ->whereKey($model)
                ->exists();
        }

        return $match;
    }

    /**
     * Determine if the model is not the related instance of the relationship.
     */
    public function isNot(?Model $model): bool
    {
        return ! $this->is($model);
    }

    /**
     * Get the value of the parent model's key.
     */
    abstract public function getParentKey(): mixed;

    /**
     * Get the value of the model's related key.
     */
    abstract protected function getRelatedKeyFrom(Model $model): mixed;

    /**
     * Compare the parent key with the related key.
     */
    protected function compareKeys(mixed $parentKey, mixed $relatedKey): bool
    {
        if ($parentKey === null || $relatedKey === null) {
            return false;
        }

        return $this instanceof BelongsTo
            // @phpstan-ignore argument.type (only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this)
            ? $this->related->matchesForeignKey($this->ownerKey, $relatedKey, $parentKey)
            : $this->parent->matchesForeignKey($this->localKey, $parentKey, $relatedKey);
    }
}
