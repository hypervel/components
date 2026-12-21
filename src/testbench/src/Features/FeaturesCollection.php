<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Features;

use Closure;
use Hypervel\Support\Collection;

/**
 * Collection for deferred testing feature callbacks.
 *
 * @internal
 *
 * @extends Collection<int, mixed>
 */
final class FeaturesCollection extends Collection
{
    /**
     * Handle attribute callbacks.
     */
    public function handle(?Closure $callback = null): void
    {
        if ($this->isEmpty()) {
            return;
        }

        $this->each($callback ?? static fn ($attribute) => value($attribute));
    }
}
