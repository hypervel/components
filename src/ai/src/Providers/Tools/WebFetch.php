<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers\Tools;

use function array_values;

class WebFetch extends ProviderTool
{
    /**
     * Create a web fetch tool with optional search limits and allowed domains.
     *
     * @param array<int, string> $allowedDomains
     */
    public function __construct(
        public ?int $maxSearches = null,
        public array $allowedDomains = [],
    ) {
        $this->allowedDomains = array_values($allowedDomains);
    }

    /**
     * Set the maximum number of searches.
     */
    public function max(int $max): self
    {
        $this->maxSearches = $max;

        return $this;
    }

    /**
     * Set the allowed domains.
     *
     * @param array<int, string> $domains
     */
    public function allow(array $domains): self
    {
        $this->allowedDomains = array_values($domains);

        return $this;
    }
}
