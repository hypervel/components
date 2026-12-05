<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Exceptions\TenancyException;

/** @internal */
class ModelPersistence
{
    /**
     * Save the model before continuing the tenant operation.
     */
    public static function save(Model $model): void
    {
        if (! $model->save()) {
            throw TenancyException::persistenceCancelled($model, 'save');
        }
    }

    /**
     * Delete the model before continuing the tenant operation.
     */
    public static function delete(Model $model): void
    {
        if ($model->delete() === false) {
            throw TenancyException::persistenceCancelled($model, 'delete');
        }
    }
}
