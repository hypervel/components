<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Data;

use Throwable;

/**
 * @template TResult
 */
class TokenAcquisitionResult
{
    public bool $completed = false;

    /** @var TResult */
    public mixed $value;

    public ?Throwable $error = null;
}
