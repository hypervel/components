<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\Collection;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Read raw columns into explicit output fields without constructing a model per row.
 *
 * @template TModel of Model
 */
final class ReadProjection
{
    /** @var array<string, null|Closure> */
    private array $fields;

    /** @var array<string, array<string, null|Closure>> */
    private array $relatedFields = [];

    /**
     * Define the output fields and the keys needed to match related rows.
     *
     * @param Builder<TModel> $builder
     * @param array<array-key, Closure|string> $fields
     * @param array<string, array<array-key, Closure|string>> $relations
     */
    public function __construct(private Builder $builder, array $fields, array $relations = [])
    {
        $this->fields = self::formatters($fields);

        foreach ($relations as $name => $relatedFields) {
            if (array_key_exists($name, $this->fields)) {
                throw new InvalidArgumentException("Projection relationship [{$name}] conflicts with a field.");
            }

            $this->relatedFields[$name] = self::formatters($relatedFields);
        }
    }

    /**
     * Get the projected rows.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function get(): Collection
    {
        [$query, $columns, $relations] = $this->prepare();

        return $this->mapRows($query->get($columns), $relations);
    }

    /**
     * Get the first projected row.
     *
     * @return null|array<string, mixed>
     */
    public function first(): ?array
    {
        [$query, $columns, $relations] = $this->prepare();

        return $this->mapRows($query->limit(1)->get($columns), $relations)->first();
    }

    /**
     * Paginate the projected rows.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>, Collection<int, array<string, mixed>>>
     */
    public function paginate(?int $perPage = null, string $pageName = 'page', ?int $page = null): LengthAwarePaginator
    {
        [$query, $columns, $relations] = $this->prepare();
        $paginator = $query->paginate($perPage ?? $this->builder->getModel()->getPerPage(), $columns, $pageName, $page);

        return $paginator->setCollection($this->mapRows($paginator->getCollection(), $relations));
    }

    /**
     * Resolve both the parent query and its eager-load constraints after applying scopes.
     *
     * @return array{QueryBuilder, list<string>, array<string, array{BelongsTo, string, null|Closure}>}
     */
    private function prepare(): array
    {
        $builder = (clone $this->builder)->applyScopesForProjection();
        $columns = $this->fields;
        $relations = [];

        foreach (array_keys($this->relatedFields) as $name) {
            $relation = $builder->getRelation($name);

            if (! $relation instanceof BelongsTo || $relation instanceof MorphTo || ($ownerKey = $relation->getOwnerKeyName()) === null) {
                throw new InvalidArgumentException("Projection relationship [{$name}] must be a belongs-to relationship with an owner key.");
            }

            $columns[$relation->getForeignKeyName()] = null;
            $relations[$name] = [$relation, $ownerKey, $builder->getEagerLoads()[$name] ?? null];
        }

        return [$builder->getQuery(), $builder->qualifyColumns(array_keys($columns)), $relations];
    }

    /**
     * Format each related row once and share its value across matching parents.
     *
     * @param array<string, array{BelongsTo, string, null|Closure}> $relations
     * @return Collection<int, array<string, mixed>>
     */
    private function mapRows(Collection $rows, array $relations): Collection
    {
        $output = [];
        $records = [];
        foreach ($rows as $row) {
            $record = (array) $row;
            $records[] = $record;
            $output[] = self::mapFields($record, $this->fields);
        }

        foreach ($relations as $name => [$relation, $ownerKey, $constraint]) {
            $foreignKey = $relation->getForeignKeyName();
            $keys = [];

            foreach ($records as $record) {
                $key = self::column($record, $foreignKey);
                if ($key !== null) {
                    $keys[$key] = $key;
                }
            }

            $related = $keys === [] ? [] : $this->loadRelated($relation, $ownerKey, $constraint, array_values($keys), $this->relatedFields[$name]);

            foreach ($records as $index => $record) {
                $output[$index][$name] = $record[$foreignKey] === null ? null : ($related[$record[$foreignKey]] ?? null);
            }
        }

        return new Collection($output);
    }

    /**
     * Index the projected related rows by their original database keys.
     */
    private function loadRelated(BelongsTo $relation, string $ownerKey, ?Closure $constraint, array $keys, array $fields): array
    {
        $relation->whereIn($relation->getQualifiedOwnerKeyName(), $keys);
        if ($constraint !== null) {
            $constraint($relation);
        }

        $columns = $relation->getRelated()->qualifyColumns(array_keys($fields + [$ownerKey => null]));
        $related = [];
        foreach ($relation->getQuery()->applyScopesForProjection()->getQuery()->get($columns) as $row) {
            $record = (array) $row;
            $related[self::column($record, $ownerKey)] = self::mapFields($record, $fields);
        }

        return $related;
    }

    /**
     * Index the requested database columns by name.
     *
     * @param array<array-key, Closure|string> $fields
     * @return array<string, null|Closure>
     */
    private static function formatters(array $fields): array
    {
        if ($fields === []) {
            throw new InvalidArgumentException('A read projection requires at least one field.');
        }

        $result = [];
        foreach ($fields as $key => $field) {
            if (is_int($key) && is_string($field)) {
                $result[$field] = null;
            } elseif (is_string($key) && $field instanceof Closure) {
                $result[$key] = $field;
            } else {
                throw new InvalidArgumentException('Use column names or closures keyed by column name in a read projection.');
            }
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
