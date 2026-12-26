<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\MissingAttributeException;

class MorphPivot extends Pivot
{
    /**
     * The type of the polymorphic relation.
     *
     * Explicitly define this so it's not included in saved attributes.
     */
    protected string $morphType;

    /**
     * The value of the polymorphic relation.
     *
     * Explicitly define this so it's not included in saved attributes.
     *
     * @var class-string|string
     */
    protected string $morphClass;

    /**
     * Set the keys for a select query.
     *
     * AsPivot also calls this method for saves, so the morph constraint belongs here only.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery(Builder $query): Builder
    {
        $query->where($this->morphType, $this->morphClass);

        return parent::setKeysForSelectQuery($query);
    }

    /**
     * Delete the pivot model record from the database.
     */
    public function delete(): int
    {
        if ($this->primaryKey !== null && isset($this->attributes[$this->getKeyName()])) {
            return (int) parent::delete();
        }

        if ($this->fireModelEvent('deleting') === false) {
            return 0;
        }

        $this->touchOwners();

        $query = $this->getDeleteQuery();

        $query->where($this->morphType, $this->morphClass);

        return tap($query->delete(), function () {
            $this->exists = false;

            $this->fireModelEvent('deleted', false);
        });
    }

    /**
     * Get the morph type for the pivot.
     */
    public function getMorphType(): string
    {
        return $this->morphType;
    }

    /**
     * Set the morph type for the pivot.
     *
     * @return $this
     */
    public function setMorphType(string $morphType): static
    {
        $this->morphType = $morphType;

        return $this;
    }

    /**
     * Set the morph class for the pivot.
     *
     * @param class-string|string $morphClass
     * @return $this
     */
    public function setMorphClass(string $morphClass): static
    {
        $this->morphClass = $morphClass;

        return $this;
    }

    /**
     * Get the queueable identity for the entity.
     *
     * @throws MissingAttributeException
     */
    public function getQueueableId(): mixed
    {
        $id = parent::getQueueableId();

        if ($this->primaryKey !== null && isset($this->attributes[$this->getKeyName()])) {
            return $id;
        }

        return $id . ':' . $this->morphType . ':' . $this->morphClass;
    }

    /**
     * Include the morph type in the compound key.
     *
     * @param Builder<static> $query
     * @param array<int, string> $segments
     * @return Builder<static>
     */
    protected function applyPivotRestorationConstraints(Builder $query, array $segments): Builder
    {
        return parent::applyPivotRestorationConstraints($query, $segments)
            ->where($segments[4], $segments[5]);
    }
}
