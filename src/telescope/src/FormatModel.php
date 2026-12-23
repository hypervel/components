<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Support\Arr;

use function array_map;
use function get_class;
use function Hypervel\Support\enum_value;
use function implode;

class FormatModel
{
    /**
     * Format the given model to a readable string.
     */
    public static function given(Model $model): string
    {
        if ($model instanceof Pivot && ! $model->incrementing) {
            $keys = [
                $model->getAttribute($model->getForeignKey()),
                $model->getAttribute($model->getRelatedKey()),
            ];
        } else {
            $keys = $model->getKey();
        }

        return get_class($model) . ':' . implode('_', array_map(enum_value(...), Arr::wrap($keys)));
    }
}
