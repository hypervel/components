<?php

declare(strict_types=1);

namespace Hypervel\Container;

/**
 * A fork cannot capture scoped dependencies until every enclosing worker build has finished.
 *
 * @internal
 */
final class WorkerServiceBuild
{
    public function __construct(
        public ?string $service {
            // A fork keeps this marker even after its parent clears the service.
            get => $this->service ?? $this->previous?->service;
        },
        private readonly ?self $previous,
    ) {
    }
}
