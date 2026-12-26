<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Str;

use function in_array;

trait HasUniqueStringIds
{
    /**
     * Generate a new unique key for the model.
     */
    abstract public function newUniqueId(): string;

    /**
     * Determine if given key is valid.
     */
    abstract protected function isValidUniqueId(mixed $value): bool;

    /**
     * Initialize the trait.
     */
    public function initializeHasUniqueStringIds(): void
    {
        $this->usesUniqueIds = true;
    }

    /**
     * Get the columns that should receive a unique identifier.
     *
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return $this->usesUniqueIds() ? [$this->getKeyName()] : parent::uniqueIds();
    }

    /**
     * Retrieve the model for a bound value.
     *
     * @template TModel of Model
     * @template TQuery of Builder<*>|Relation<*, *, *>
     *
     * @param TModel|TQuery $query
     * @return ($query is Model ? Builder<TModel> : TQuery)
     *
     * @throws ModelNotFoundException
     */
    public function resolveRouteBindingQuery(Model|Builder|Relation $query, mixed $value, ?string $field = null): Builder|Relation
    {
        // Scoped bindings through HasManyThrough and BelongsToMany qualify the field with the related table.
        $column = $field === null || $field === '' ? $this->getRouteKeyName() : Str::afterLast($field, '.');

        if (in_array($column, $this->uniqueIds(), true) && ! $this->isValidUniqueId($value)) {
            $this->handleInvalidUniqueId($value, $field);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }

    /**
     * Get the auto-incrementing key type.
     */
    public function getKeyType(): string
    {
        if ($this->primaryKey !== null && in_array($this->getKeyName(), $this->uniqueIds(), true)) {
            return 'string';
        }

        return parent::getKeyType();
    }

    /**
     * Get the value indicating whether the IDs are incrementing.
     */
    public function getIncrementing(): bool
    {
        if ($this->primaryKey !== null && in_array($this->getKeyName(), $this->uniqueIds(), true)) {
            return false;
        }

        return parent::getIncrementing();
    }

    /**
     * Throw an exception for the given invalid unique ID.
     *
     * @throws ModelNotFoundException
     */
    protected function handleInvalidUniqueId(mixed $value, ?string $field): never
    {
        throw (new ModelNotFoundException)->setModel($this::class, $value);
    }
}
