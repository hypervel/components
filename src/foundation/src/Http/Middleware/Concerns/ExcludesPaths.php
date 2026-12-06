<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http\Middleware\Concerns;

use Hypervel\Http\Middleware\Concerns\MatchesRequestPaths;
use Hypervel\Http\Request;

trait ExcludesPaths
{
    use MatchesRequestPaths;

    /**
     * Determine if the request has a URI that should be excluded.
     */
    protected function inExceptArray(Request $request): bool
    {
        return $this->requestMatchesPaths($request, $this->getExcludedPaths());
    }

    /**
     * Get the URIs that should be excluded.
     */
    public function getExcludedPaths(): array
    {
        return $this->except ?? [];
    }
}
