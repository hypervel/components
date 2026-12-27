<?php

declare(strict_types=1);

namespace Hypervel\Container;

/**
 * @internal
 */
final class WorkerServiceBuild
{
    /**
     * Track the service until its build or extension finishes.
     */
    public function __construct(public ?string $service)
    {
    }
}
