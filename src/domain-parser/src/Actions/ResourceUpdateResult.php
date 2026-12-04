<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Actions;

use Hypervel\DomainParser\Resources\DomainResource;
use LogicException;
use Throwable;

final readonly class ResourceUpdateResult
{
    public function __construct(
        public DomainResource $resource,
        public bool $changed,
        public ?Throwable $exception = null,
    ) {
        if ($this->changed && $this->exception !== null) {
            throw new LogicException(
                'A failed resource update cannot be marked as changed.',
            );
        }
    }

    /**
     * Determine whether the update failed.
     */
    public function failed(): bool
    {
        return $this->exception !== null;
    }
}
