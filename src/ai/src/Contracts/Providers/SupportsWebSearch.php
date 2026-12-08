<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts\Providers;

use Hypervel\Ai\Providers\Tools\WebSearch;

interface SupportsWebSearch
{
    /**
     * Get the web search tool options for the provider.
     *
     * @return array<string, mixed>
     */
    public function webSearchToolOptions(WebSearch $search): array;
}
