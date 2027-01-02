<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\StrCache;

use function array_key_exists;
use function array_replace;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function rawurldecode;
use function rawurlencode;
use function sprintf;
use function str_contains;
use function str_replace;
use function substr;

trait AsPivot
{
    /**
     * The parent model of the relationship.
     */
    public ?Model $pivotParent = null;

    /**
     * The related model of the relationship.
     */
    public ?Model $pivotRelated = null;

    /**
     * The relation's timestamp columns, with null for a disabled column.
     *
     * @var null|array{?string, ?string}
     */
    protected ?array $pivotTimestamps = null;

    /**
     * The name of the foreign key column.
     */
    protected string $foreignKey;

    /**
     * The name of the "other key" column.
     */
    protected string $relatedKey;

    /**
     * The relation-owned predicate groups that identify this pivot row.
     *
     * @var null|list<list<array{string, array<int, mixed>}>>
     */
    protected ?array $pivotConstraints = null;

    /**
     * Create a new pivot model instance.
     *
     * @param array<array-key, mixed> $attributes
     */
    public static function fromAttributes(Model $parent, array $attributes, string $table, bool $exists = false): static
    {
        return static::createPivot($parent, $attributes, $table, $exists, null);
    }

    /**
     * Create a pivot from stored values or fill it with the supplied attributes.
     *
     * @internal
     *
     * @param array<array-key, mixed> $attributes
     * @param null|array{?string, ?string} $timestamps
     */
    public static function createPivot(Model $parent, array $attributes, string $table, bool $exists, ?array $timestamps, bool $raw = false): static
    {
        $instance = new static;
        $instance->pivotParent = $parent;
        $instance->pivotTimestamps = $timestamps;
        $instance->timestamps = $instance->shouldUseTimestamps($attributes, $exists);

        // The pivot model is a "dynamic" model since we will set the tables dynamically
        // for the instance. This allows it work for any intermediate tables for the
        // many to many relationship that are defined by this developer's classes.
        $instance->setConnection($parent->getConnectionName())->setTable($table);

        // Filling a database row can truncate a timestamp that identifies the pivot.
        if ($raw) {
            $instance->setRawAttributes($attributes, sync: $exists);
        } else {
            $instance->forceFill($attributes)->syncOriginal();
        }

        $instance->exists = $exists;

        return $instance;
    }

    /**
     * Create a new pivot model from raw values returned from a query.
     *
     * @param array<array-key, mixed> $attributes
     */
    public static function fromRawAttributes(Model $parent, array $attributes, string $table, bool $exists = false): static
    {
        $instance = static::fromAttributes($parent, [], $table, $exists);

        $instance->timestamps = $instance->shouldUseTimestamps($attributes, $exists);

        $original = $instance->getRawOriginal();

        $instance->setRawAttributes(
            $original === [] ? $attributes : array_replace($original, $attributes),
            $exists
        );

        return $instance;
    }

    /**
     * Set the keys for a select query.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery(Builder $query): Builder
    {
        if ($this->primaryKey !== null && isset($this->attributes[$this->getKeyName()])) {
            return parent::setKeysForSelectQuery($query);
        }

        $keys = $this->getPivotKeysForQuery();

        $query->where($this->foreignKey, $keys[$this->foreignKey])
            ->where($this->relatedKey, $keys[$this->relatedKey]);

        return $this->applyPivotConstraints($query);
    }

    /**
     * Set the keys for a save update query.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery(Builder $query): Builder
    {
        return $this->setKeysForSelectQuery($query);
    }

    /**
     * Delete the pivot model record from the database.
     *
     * Returns affected row count (int) rather than bool|null because pivots
     * use query builder deletion with compound keys.
     */
    public function delete(): int
    {
        if ($this->primaryKey !== null && isset($this->attributes[$this->getKeyName()])) {
            return (int) parent::delete();
        }

        $this->getConnectionForWrite();

        if ($this->fireModelEvent('deleting') === false) {
            return 0;
        }

        $this->touchOwners();

        return tap($this->getDeleteQuery()->delete(), function () {
            $this->exists = false;

            $this->fireModelEvent('deleted', false);
        });
    }

    /**
     * Get the query builder for a delete operation on the pivot.
     *
     * @return Builder<static>
     */
    protected function getDeleteQuery(): Builder
    {
        $query = $this->newQueryWithoutRelationships()->where($this->getPivotKeysForQuery());

        return $this->applyPivotConstraints($query);
    }

    /**
     * Apply the relation-owned predicates to a pivot identity query.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    protected function applyPivotConstraints(Builder $query): Builder
    {
        if ($this->pivotConstraints === null) {
            return $query;
        }

        foreach ($this->pivotConstraints as $group) {
            $query->where(static function (Builder $query) use ($group): void {
                foreach ($group as [$method, $arguments]) {
                    $query->{$method}(...$arguments);
                }
            });
        }

        return $query;
    }

    /**
     * Read original values using the timestamp columns configured by the relationship.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    public function getOriginal(?string $key = null, mixed $default = null): mixed
    {
        $pivot = new static;
        $pivot->pivotParent = $this->pivotParent;
        $pivot->pivotRelated = $this->pivotRelated;
        $pivot->pivotTimestamps = $this->pivotTimestamps;
        $pivot->timestamps = $this->timestamps;
        $pivot->setConnection($this->getConnectionName());

        if ($this->table !== null) {
            $pivot->setTable($this->table);
        }

        return $pivot->setRawAttributes($this->original, sync: true)
            ->getOriginalWithoutRewindingModel($key, $default);
    }

    /**
     * Prepare the compound key for database binding.
     *
     * @return array<array-key, mixed>
     */
    private function getPivotKeysForQuery(): array
    {
        return $this->prepareBinaryAttributesForDatabase([
            $this->foreignKey => $this->getPivotKeyForQuery($this->foreignKey),
            $this->relatedKey => $this->getPivotKeyForQuery($this->relatedKey),
        ]);
    }

    /**
     * Get a pivot key for a query.
     *
     * @throws MissingAttributeException
     */
    protected function getPivotKeyForQuery(string $column): mixed
    {
        // Casting a stored timestamp before binding it can drop the fraction that distinguishes two rows.
        $value = array_key_exists($column, $this->original)
            ? $this->original[$column]
            : (array_key_exists($column, $this->attributes) ? $this->attributes[$column] : $this->getAttribute($column));

        if ($value === null) {
            throw new MissingAttributeException($this, $column);
        }

        return $value;
    }

    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        if (! isset($this->table)) {
            $this->setTable(str_replace(
                '\\',
                '',
                StrCache::snake(StrCache::singular(class_basename($this)))
            ));
        }

        // @phpstan-ignore return.type (`setTable()` has just set the table)
        return $this->table;
    }

    /**
     * Get the foreign key column name.
     */
    public function getForeignKey(): string
    {
        return $this->foreignKey;
    }

    /**
     * Get the "related key" column name.
     */
    public function getRelatedKey(): string
    {
        return $this->relatedKey;
    }

    /**
     * Get the "related key" column name.
     */
    public function getOtherKey(): string
    {
        return $this->getRelatedKey();
    }

    /**
     * Set the key names for the pivot model instance.
     *
     * @return $this
     */
    public function setPivotKeys(string $foreignKey, string $relatedKey): static
    {
        $this->foreignKey = $foreignKey;

        $this->relatedKey = $relatedKey;

        return $this;
    }

    /**
     * Set the relation-owned predicate groups for the pivot model.
     *
     * @param list<list<array{string, array<int, mixed>}>> $constraints
     * @return $this
     */
    public function setPivotConstraints(array $constraints): static
    {
        $this->pivotConstraints = $constraints;

        return $this;
    }

    /**
     * Set the related model of the relationship.
     *
     * @return $this
     */
    public function setRelatedModel(?Model $related = null): static
    {
        $this->pivotRelated = $related;

        return $this;
    }

    /**
     * Determine whether the pivot can maintain its timestamps.
     *
     * @param array<array-key, mixed> $attributes
     */
    private function shouldUseTimestamps(array $attributes, bool $exists): bool
    {
        if (! $this->hasTimestampAttributes($attributes)) {
            return false;
        }

        // An insert would also write the creation column, even if only updated_at was selected.
        return $exists
            || ($column = $this->getCreatedAtColumn()) === null
            || $column === ''
            || array_key_exists($column, $attributes);
    }

    /**
     * Determine whether the pivot or the given attributes have timestamp columns.
     *
     * @param null|array<array-key, mixed> $attributes
     */
    public function hasTimestampAttributes(?array $attributes = null): bool
    {
        if ($attributes === []) {
            return false;
        }

        $attributes ??= $this->attributes;
        $createdAt = $this->getCreatedAtColumn();

        if ($createdAt !== null && $createdAt !== '' && array_key_exists($createdAt, $attributes)) {
            return true;
        }

        $updatedAt = $this->getUpdatedAtColumn();

        return $updatedAt !== null && $updatedAt !== '' && array_key_exists($updatedAt, $attributes);
    }

    /**
     * Get the name of the "created at" column.
     */
    public function getCreatedAtColumn(): ?string
    {
        if ($this->pivotTimestamps !== null) {
            return $this->pivotTimestamps[0];
        }

        return $this->pivotParent
            ? $this->pivotParent->getCreatedAtColumn()
            : parent::getCreatedAtColumn();
    }

    /**
     * Get the name of the "updated at" column.
     */
    public function getUpdatedAtColumn(): ?string
    {
        if ($this->pivotTimestamps !== null) {
            return $this->pivotTimestamps[1];
        }

        return $this->pivotParent
            ? $this->pivotParent->getUpdatedAtColumn()
            : parent::getUpdatedAtColumn();
    }

    /**
     * Get the queueable identity for the entity.
     *
     * @throws MissingAttributeException
     */
    public function getQueueableId(): mixed
    {
        if ($this->primaryKey !== null && isset($this->attributes[$this->getKeyName()])) {
            $key = parent::getQueueableId();

            // A compound ID starts with a column name, never a colon.
            return is_string($key) && str_contains($key, ':') ? ':' . $key : $key;
        }

        $keys = $this->getPivotKeysForQuery();

        return sprintf(
            '%s:%s:%s:%s',
            $this->foreignKey,
            rawurlencode((string) self::normalizeKeyValue($keys[$this->foreignKey], 'string')),
            $this->relatedKey,
            rawurlencode((string) self::normalizeKeyValue($keys[$this->relatedKey], 'string'))
        );
    }

    /**
     * Get a new query to restore one or more models by their queueable IDs.
     *
     * @return Builder<static>
     */
    public function newQueryForRestoration(array|int|string $ids): Builder
    {
        if (is_array($ids)) {
            return $this->newQueryForCollectionRestoration($ids);
        }

        $id = $this->parseQueueableId($ids);

        return is_array($id)
            ? $this->applyPivotRestorationConstraints($this->newQueryWithoutScopes(), $id)
            : parent::newQueryForRestoration($id);
    }

    /**
     * Get a new query to restore multiple models by their queueable IDs.
     *
     * @param array<array-key, int|string> $ids
     * @return Builder<static>
     */
    protected function newQueryForCollectionRestoration(array $ids): Builder
    {
        $primaryKeys = [];
        $constraints = null;

        // Only some pivots in the collection may have been loaded with their primary key.
        foreach ($ids as $id) {
            $key = $this->parseQueueableId($id);

            if (! is_array($key)) {
                $primaryKeys[] = $key;
                continue;
            }

            $boolean = $constraints === null ? 'and' : 'or';
            $constraints ??= $this->newModelQuery();
            $constraints->where(fn ($query) => $this->applyPivotRestorationConstraints($query, $key), boolean: $boolean);
        }

        if ($constraints === null) {
            return parent::newQueryForRestoration($primaryKeys);
        }

        if ($primaryKeys !== []) {
            $constraints->orWhereKey($primaryKeys);
        }

        // Additional restoration constraints must apply to every alternative.
        $query = $this->newQueryWithoutScopes();
        $query->getQuery()->addNestedWhereQuery($constraints->getQuery());

        return $query;
    }

    /**
     * Parse a primary key or the segments of a compound pivot ID.
     *
     * @return array<int, string>|int|string
     */
    private function parseQueueableId(int|string $id): array|int|string
    {
        if (is_int($id) || ! str_contains($id, ':')) {
            return $id;
        }

        return $id[0] === ':' ? substr($id, 1) : explode(':', $id, 6);
    }

    /**
     * Constrain the query to the stored keys in a compound queueable ID.
     *
     * @param Builder<static> $query
     * @param array<int, string> $segments
     * @return Builder<static>
     */
    protected function applyPivotRestorationConstraints(Builder $query, array $segments): Builder
    {
        [$foreignKey, $foreignValue, $relatedKey, $relatedValue] = $segments;
        $keys = $this->prepareBinaryAttributesForDatabase([
            $foreignKey => rawurldecode($foreignValue),
            $relatedKey => rawurldecode($relatedValue),
        ]);

        return $query->where($foreignKey, $keys[$foreignKey])
            ->where($relatedKey, $keys[$relatedKey]);
    }

    /**
     * Unset all the loaded relations for the instance.
     *
     * @return $this
     */
    public function unsetRelations(): static
    {
        $this->pivotParent = null;
        $this->pivotRelated = null;
        $this->relations = [];

        return $this;
    }
}
