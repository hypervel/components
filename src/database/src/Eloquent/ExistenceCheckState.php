<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Context\NonCopyableContext;

/**
 * An existence check follows one call stack and must not reach child coroutines.
 *
 * @internal
 */
class ExistenceCheckState implements NonCopyableContext
{
    public ?Model $model = null;

    public ?string $key = null;
}
