<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use OutOfBoundsException;

use function spl_object_id;
use function sprintf;

class MissingAttributeException extends OutOfBoundsException
{
    private readonly int $modelId;

    /**
     * Create a new missing attribute exception instance.
     */
    public function __construct(Model $model, private readonly string $key)
    {
        $this->modelId = spl_object_id($model);

        parent::__construct(sprintf(
            'The attribute [%s] either does not exist or was not retrieved for model [%s].',
            $key,
            $model::class
        ));
    }

    /**
     * Determine whether this exception reports the given model and, optionally, attribute.
     *
     * @internal
     */
    public function isFor(Model $model, ?string $key = null): bool
    {
        return $this->modelId === spl_object_id($model) && ($key === null || $this->key === $key);
    }
}
