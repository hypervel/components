<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\HasOneOrMany;
use Hypervel\Database\Eloquent\Relations\HasOneOrManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOneThrough;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphOne;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Select and assemble the explicit fields of a batch of raw rows.
 *
 * @phpstan-type ProjectableRelation BelongsTo|HasOneOrMany|HasOneOrManyThrough|BelongsToMany
 *
 * @internal
 */
final class ProjectionMapper
{
    /** @var array<string, null|Closure> */
    private array $fields;

    /** @var array<string, array|MorphProjection> */
    private array $relatedFields = [];

    /**
     * Define the output fields and the keys needed to match related rows.
     *
     * @param array<array-key, mixed> $fields
     * @param array<string, array|MorphProjection> $relations
     */
    public function __construct(array $fields, array $relations = [])
    {
        foreach ($fields as $key => $value) {
            if (is_string($key) && (is_array($value) || $value instanceof MorphProjection)) {
                if (array_key_exists($key, $relations)) {
                    throw new InvalidArgumentException("Duplicate projection relationship [{$key}].");
                }
                $relations[$key] = $value;
                unset($fields[$key]);
            }
        }

        $this->fields = self::formatters($fields);

        foreach ($relations as $name => $relatedFields) {
            if (array_key_exists($name, $this->fields)) {
                throw new InvalidArgumentException("Projection relationship [{$name}] conflicts with a field.");
            }

            if ($relatedFields === []) {
                throw new InvalidArgumentException("Projection relationship [{$name}] requires a field selection.");
            }
            $this->relatedFields[$name] = $relatedFields;
        }
    }

    /**
     * Resolve both the parent query and its eager-load constraints after applying scopes.
     *
     * @return array{QueryBuilder, list<string>, array<string, array{ProjectableRelation, string, null|Closure}>, Builder}
     */
    public function prepare(Builder $builder, bool $ordered = false): array
    {
        $builder = $builder->applyScopesForProjection($ordered);
        $relations = $this->relationsFor($builder);
        $columns = $this->fields;

        foreach ($relations as [$relation, $parentKey]) {
            $columns[$parentKey] = null;
            if ($relation instanceof MorphTo) {
                $columns[$relation->getMorphType()] = null;
            }
        }

        return [$builder->getQuery(), $builder->qualifyColumns(array_keys($columns)), $relations, $builder];
    }

    /**
     * Resolve fresh relation queries for a batch so key predicates do not accumulate across chunks.
     *
     * @return array<string, array{ProjectableRelation, string, null|Closure}>
     */
    public function relationsFor(Builder $builder): array
    {
        $relations = [];

        foreach (array_keys($this->relatedFields) as $name) {
            $relation = $builder->getRelation($name);

            // Custom eager-loading and matching hooks can depend on hydrated models.
            $parentKey = match ($relation::class) {
                BelongsTo::class, MorphTo::class => $relation->getForeignKeyName(),
                BelongsToMany::class, MorphToMany::class => $relation->getParentKeyName(),
                HasOne::class, HasMany::class, HasOneThrough::class, HasManyThrough::class,
                MorphOne::class, MorphMany::class => $relation->getLocalKeyName(),
                default => throw new InvalidArgumentException(sprintf('Read projection relationship [%s] uses unsupported relation class [%s].', $name, $relation::class)),
            };
            if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo && $relation->getOwnerKeyName() === null) {
                throw new InvalidArgumentException("Projection relationship [{$name}] requires an owner key.");
            }
            if (! $relation instanceof MorphTo && $this->relatedFields[$name] instanceof MorphProjection) {
                throw new InvalidArgumentException("Type-specific fields require a morph-to relationship [{$name}].");
            }
            $relations[$name] = [$relation, $parentKey, $builder->getEagerLoads()[$name] ?? null];
        }

        return $relations;
    }

    /**
     * Format each related row once and share its value across matching parents.
     *
     * @param array<string, array{ProjectableRelation, string, null|Closure}> $relations
     * @return Collection<int, array<string, mixed>>
     */
    public function mapRows(Collection $rows, array $relations): Collection
    {
        $output = [];
        $records = [];
        foreach ($rows as $row) {
            $record = (array) $row;
            $records[] = $record;
            $output[] = self::mapFields($record, $this->fields);
        }

        foreach ($relations as $name => [$relation, $parentKey, $constraint]) {
            $definition = $this->relatedFields[$name];
            if ($relation instanceof MorphTo) {
                $this->matchMorphTo($relation, $name, $definition, $constraint, $records, $output);
                continue;
            }

            $many = $relation instanceof HasMany || $relation instanceof MorphMany
                || $relation instanceof BelongsToMany || $relation instanceof HasManyThrough;
            $keys = [];
            foreach ($records as $record) {
                $key = self::column($record, $parentKey);
                if ($key !== null) {
                    $keys[$key] = $key;
                }
            }

            $matches = [];
            if ($keys !== []) {
                $relation->addEagerConstraintsForKeys(array_values($keys));
                if ($constraint !== null) {
                    $constraint($relation);
                }
                $matches = $this->readRelation($relation, $definition, $many);
            }

            foreach ($records as $index => $record) {
                $key = $record[$parentKey];
                $output[$index][$name] = $key === null ? ($many ? [] : null) : ($matches[$key] ?? ($many ? [] : null));
            }
        }

        return new Collection($output);
    }

    /**
     * Read the related rows and group them by the original matching column.
     */
    private function readRelation(BelongsTo|HasOneOrMany|HasOneOrManyThrough|BelongsToMany $relation, array $definition, bool $many): array
    {
        $pivot = [];
        $pivotName = null;
        $extra = [];
        if ($relation instanceof BelongsToMany) {
            $pivotName = $relation->getPivotAccessor();
            if (is_array($definition[$pivotName] ?? null)) {
                $pivot = self::formatters($definition[$pivotName]);
                unset($definition[$pivotName]);
            }
            $matchingColumn = $relation->getQualifiedForeignPivotKeyName();
            foreach ($pivot as $column => $formatter) {
                $extra[$column] = $relation->qualifyPivotColumn($column);
            }
        } elseif ($relation instanceof HasOneOrManyThrough) {
            $matchingColumn = $relation->getQualifiedFirstKeyName();
        } elseif ($relation instanceof HasOneOrMany) {
            $matchingColumn = $relation->getQualifiedForeignKeyName();
        } else {
            $matchingColumn = $relation->getQualifiedOwnerKeyName();
        }

        return self::readMatches($relation->getQuery(), $definition, $matchingColumn, $many, $pivotName, $pivot, $extra);
    }

    /**
     * Each target type has its own connection, scopes, owner key and field selection.
     */
    private function matchMorphTo(MorphTo $relation, string $name, array|MorphProjection $definition, ?Closure $constraint, array $records, array &$output): void
    {
        $foreignKey = $relation->getForeignKeyName();
        $typeColumn = $relation->getMorphType();
        $types = [];
        foreach ($records as $index => $record) {
            $output[$index][$name] = null;
            $type = self::column($record, $typeColumn);
            $key = self::column($record, $foreignKey);
            if ($type !== null && $type !== '' && $key !== null) {
                $types[$type][$key][] = $index;
            }
        }

        if ($constraint !== null) {
            $constraint($relation);
        }
        foreach ($types as $type => $parents) {
            $fields = $definition instanceof MorphProjection
                ? $definition->types[Model::getActualClassNameForMorph($type)] ?? null
                : $definition;
            if ($fields === null) {
                continue;
            }

            $model = $relation->createModelByType($type);
            $ownerKey = $relation->getDeclaredOwnerKeyName() ?? $model->getKeyName();
            $column = $model->qualifyColumn($ownerKey);
            $query = $relation->newQueryForType($model)->whereIn($column, array_keys($parents));
            foreach (self::readMatches($query, $fields, $column, false) as $key => $value) {
                foreach ($parents[$key] ?? [] as $index) {
                    $output[$index][$name] = $value;
                }
            }
        }
    }

    /**
     * Read nested projections in batches. Keep join and pivot keys separate from formatted output.
     */
    private static function readMatches(Builder $builder, array $definition, string $matchingColumn, bool $many, ?string $pivotName = null, array $pivot = [], array $extra = []): array
    {
        $child = new self($definition);
        [$query, $columns, $relations] = $child->prepare($builder);
        if ($query->columns === null) {
            $query->select($columns);
        }
        // Internal aliases must also work when the relation selects computed aliases or uses a join.
        $reserved = $child->fields;
        foreach ($columns as $column) {
            $reserved[Str::afterLast($column, '.')] = true;
        }
        $alias = '__projection_key';
        while (array_key_exists($alias, $reserved)) {
            $alias .= '_';
        }
        $query->addSelect($matchingColumn . ' as ' . $alias);
        $aliases = [];
        foreach ($extra as $key => $column) {
            $pivotAlias = $alias . '_pivot_' . count($aliases);
            while (array_key_exists($pivotAlias, $reserved)) {
                $pivotAlias .= '_';
            }
            $aliases[$key] = $pivotAlias;
            $query->addSelect($column . ' as ' . $pivotAlias);
        }

        $rows = $query->get();
        $values = $relations === [] ? [] : $child->mapRows($rows, $relations)->all();
        $result = [];
        foreach ($rows as $index => $row) {
            $record = (array) $row;
            $key = self::column($record, $alias);
            $value = $values[$index] ?? self::mapFields($record, $child->fields);
            if ($pivot !== []) {
                $attributes = [];
                foreach ($aliases as $field => $pivotAlias) {
                    $attributes[$field] = self::column($record, $pivotAlias);
                }
                $value[$pivotName] = self::mapFields($attributes, $pivot);
            }
            if ($many) {
                $result[$key][] = $value;
            } else {
                $result[$key] ??= $value;
            }
        }

        return $result;
    }

    /**
     * Index the requested database columns by name.
     *
     * @param array<array-key, Closure|string> $fields
     * @return array<string, null|Closure>
     */
    private static function formatters(array $fields): array
    {
        $result = [];
        foreach ($fields as $key => $field) {
            if (is_int($key) && is_string($field)) {
                $name = $field;
                $formatter = null;
            } elseif (is_string($key) && $field instanceof Closure) {
                $name = $key;
                $formatter = $field;
            } else {
                throw new InvalidArgumentException('Use column names or closures keyed by column name in a read projection.');
            }
            if ($name === '*' || str_ends_with($name, '.*')) {
                throw new InvalidArgumentException('Read projections require explicit column names instead of wildcards.');
            }

            $result[$name] = $formatter;
        }

        return $result;
    }

    /**
     * Read the requested fields using their declared output formats.
     */
    private static function mapFields(array $record, array $fields): array
    {
        $output = [];
        foreach ($fields as $name => $formatter) {
            $value = self::column($record, $name);
            $output[$name] = $formatter === null ? $value : $formatter($value);
        }

        return $output;
    }

    /**
     * An explicit select or scope may have removed a required output or matching column.
     */
    private static function column(array $record, string $name): mixed
    {
        if (! array_key_exists($name, $record)) {
            throw new UnexpectedValueException("Read projection requires selected column [{$name}].");
        }

        return $record[$name];
    }
}
