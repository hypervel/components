<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use RuntimeException;

final class ModelWriteCanceledException extends RuntimeException
{
    public function __construct(Model $model, string $operation)
    {
        parent::__construct("The {$operation} operation was canceled for [" . $model::class . ']. Check the model event listeners.');
    }
}
