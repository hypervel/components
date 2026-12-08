<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Queue;

use InvalidArgumentException;
use Stringable;

use function get_debug_type;
use function is_scalar;

class EntityNotFoundException extends InvalidArgumentException
{
    /**
     * Create a new exception instance.
     */
    public function __construct(string $type, mixed $id)
    {
        $id = is_scalar($id) || $id instanceof Stringable ? (string) $id : get_debug_type($id);

        parent::__construct("Queueable entity [{$type}] not found for ID [{$id}].");
    }
}
