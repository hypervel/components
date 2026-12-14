<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Hypervel\Database\Eloquent\Model;
use RuntimeException;

use function sprintf;

class TenancyException extends RuntimeException
{
    /**
     * Report a model event that cancelled a package operation.
     */
    public static function persistenceCancelled(Model $model, string $operation): self
    {
        return new self(sprintf('A model listener cancelled the %s of [%s].', $operation, $model::class));
    }
}
