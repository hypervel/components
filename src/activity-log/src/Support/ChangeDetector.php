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
use stdClass;

class ChangeDetector
{
    /**
     * Resolve an attribute through singular model relationships.
     *
     * @return array<string, mixed>
     */
    public static function resolveRelatedAttribute(Model $model, string $attribute): array
    {
        $segments = explode('.', $attribute);
        $relatedAttribute = array_pop($segments);

        $relatedModel = $model;

        foreach ($segments as $segment) {
            $relationName = static::resolveRelationName($relatedModel, $segment);

            if (! $relatedModel->isRelation($relationName)) {
                throw new InvalidArgumentException(
                    "Activity log attribute [{$attribute}] references undefined relation ["
                    . $relatedModel::class . "::{$relationName}].",
                );
            }

            if (! $relatedModel->relationLoaded($relationName)) {
                try {
                    $relation = Relation::withConstraintsForNestedRelation(fn () => $relatedModel->{$relationName}());
                } catch (MissingAttributeException $exception) {
                    if (! $relatedModel::preventsAccessingMissingAttributes()) {
                        throw $exception;
                    }

                    // A partial snapshot can lack the key needed to build this relation.
                    $relatedModel->setRelation($relationName, null);

                    return [$attribute => null];
                }

                // A morph ID without its type would query Eloquent's placeholder on the source table.
                $missingMorphType = $relation instanceof MorphTo
                    && in_array($relatedModel->getAttributes()[$relation->getMorphType()] ?? null, [null, ''], true)
                    && $relation->getParentKey() !== null;

                $relatedModel->setRelation($relationName, $missingMorphType ? null : $relation->getResults());
            }
            $related = $relatedModel->getRelation($relationName);

            if ($related === null) {
                return [$attribute => null];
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

        return [$attribute => $relatedModel->getAttribute($relatedAttribute)];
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
            collect($model->getAttribute($modelAttribute)),
            implode('.', $path),
        );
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
        if ($old === null) {
            return $new === null ? 0 : 1;
        }

        if ($new === null) {
            return 1;
        }

        if ($old instanceof DateInterval) {
            return CarbonInterval::make($old)->equalTo($new) ? 0 : 1;
        }

        if ($new instanceof DateInterval) {
            return CarbonInterval::make($new)->equalTo($old) ? 0 : 1;
        }

        if ($new instanceof Collection && $old instanceof Collection) {
            return static::compareValues($new->all(), $old->all());
        }

        if ($new instanceof stdClass && $old instanceof stdClass) {
            // Match Eloquent's object JSON cast: nested objects preserve both shape and scalar types.
            return serialize($new) === serialize($old) ? 0 : 1;
        }

        if (is_object($new) && is_object($old)) {
            return $new == $old ? 0 : 1;
        }

        return $new === $old ? 0 : 1;
    }
}
