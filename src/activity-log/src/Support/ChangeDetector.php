<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use Carbon\CarbonInterval;
use DateInterval;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;

use function array_find;
use function array_keys;
use function array_pop;
use function array_shift;
use function array_udiff_assoc;
use function explode;
use function get_debug_type;
use function implode;
use function is_array;
use function is_object;
use function json_encode;
use function method_exists;

class ChangeDetector
{
    /**
     * Resolve an attribute through singular model relationships.
     *
     * @return array<string, mixed>
     */
    public static function resolveRelatedAttribute(Model $model, string $attribute): array
    {
        $related = static::resolveRelatedModel($model, $attribute);

        return [$attribute => $related?->getAttribute(Str::afterLast($attribute, '.'))];
    }

    /**
     * Find the model that owns the leaf of a dotted attribute.
     *
     * @internal
     */
    public static function resolveRelatedModel(Model $model, string $attribute): ?Model
    {
        $segments = explode('.', $attribute);
        array_pop($segments);

        $relatedModel = $model;

        foreach ($segments as $segment) {
            $relationName = static::resolveRelationName($relatedModel, $segment);

            if (method_exists(Model::class, $relationName) || ! $relatedModel->isRelation($relationName)) {
                throw new InvalidArgumentException(
                    "Activity log attribute [{$attribute}] references undefined relation ["
                    . $relatedModel::class . "::{$relationName}].",
                );
            }

            if (! $relatedModel->relationLoaded($relationName)) {
                try {
                    $relation = Relation::withConstraintsForNestedRelation(fn () => $relatedModel->{$relationName}());
                    $missingMorphType = $relation instanceof MorphTo
                        && $relation->eagerLoadingPlaceholder
                        && $relation->getParentKey() !== null;

                    if ($missingMorphType) {
                        $relatedModel->ensureMorphTypeIsLoaded($relation->getMorphType(), $relation->getForeignKeyName());
                    }
                } catch (MissingAttributeException $exception) {
                    if (! $exception->isFor($relatedModel)) {
                        throw $exception;
                    }

                    // A partial snapshot can lack the keys needed to resolve the relation. Leave it unloaded.
                    return null;
                }

                if (! $relation instanceof Relation) {
                    throw new InvalidArgumentException(
                        "Activity log attribute [{$attribute}] references ["
                        . $relatedModel::class . "::{$relationName}], which does not return an Eloquent relation.",
                    );
                }

                $relatedModel->setRelation($relationName, $missingMorphType ? null : $relation->getResults());
            }
            $related = $relatedModel->getRelation($relationName);

            if ($related === null) {
                return null;
            }

            if (! $related instanceof Model) {
                throw new InvalidArgumentException(
                    "Activity log attribute [{$attribute}] must traverse singular Eloquent relations; ["
                    . get_debug_type($related) . '] returned by ['
                    . $relatedModel::class . "::{$relationName}].",
                );
            }

            $relatedModel = $related;
        }

        return $relatedModel;
    }

    /**
     * Resolve the actual relationship method name.
     */
    public static function resolveRelationName(Model $model, string $relation): string
    {
        return array_find(
            [$relation, Str::snake($relation), Str::camel($relation)],
            fn (string $method): bool => method_exists($model, $method)
                || $model->relationResolver($model::class, $method) !== null,
        ) ?? $relation;
    }

    /**
     * Resolve an attribute within a JSON value.
     */
    public static function resolveJsonAttribute(Model $model, string $attribute): mixed
    {
        $path = explode('->', $attribute);
        $modelAttribute = array_shift($path);

        return data_get(
            static::jsonPathRoot($model->getAttribute($modelAttribute)),
            implode('.', $path),
        );
    }

    /**
     * Get the fields exposed by a JSON path's root value.
     *
     * @internal
     * @return array<array-key, mixed>
     */
    public static function jsonPathRoot(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        return $value instanceof Collection ? $value->jsonSerialize() : collect($value)->all();
    }

    /**
     * Retain only changed attributes and their old values.
     *
     * @param array<string, mixed> $newAttributes
     * @param array<string, mixed> $oldAttributes
     * @return array{attributes: array<string, mixed>, old: array<string, mixed>}
     */
    public static function filterDirty(array $newAttributes, array $oldAttributes): array
    {
        $changed = array_udiff_assoc(
            $newAttributes,
            $oldAttributes,
            fn (mixed $new, mixed $old): int => static::compareValues($new, $old),
        );

        $old = collect($oldAttributes)
            ->only(array_keys($changed))
            ->all();

        return ['attributes' => $changed, 'old' => $old];
    }

    /**
     * Compare two activity attribute values.
     */
    protected static function compareValues(mixed $new, mixed $old): int
    {
        if ($new === $old) {
            return 0;
        }

        if ($new === null || $old === null) {
            return 1;
        }

        if ($old instanceof DateInterval) {
            return CarbonInterval::instance($old)->equalTo($new) ? 0 : 1;
        }

        if ($new instanceof DateInterval) {
            return CarbonInterval::instance($new)->equalTo($old) ? 0 : 1;
        }

        if (is_array($new) && is_array($old)) {
            if (array_keys($new) !== array_keys($old)) {
                return 1;
            }

            foreach ($new as $key => $value) {
                if (static::compareValues($value, $old[$key]) !== 0) {
                    return 1;
                }
            }

            return 0;
        }

        if (is_object($new) && is_object($old)) {
            return json_encode($new, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
                === json_encode($old, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) ? 0 : 1;
        }

        return 1;
    }
}
