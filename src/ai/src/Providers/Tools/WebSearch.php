<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers\Tools;

use function array_values;

class WebSearch extends ProviderTool
{
    public ?string $city = null;

    public ?string $region = null;

    public ?string $country = null;

    /**
     * Create a web search tool with optional search limits and allowed domains.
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

    /**
     * Set the user's location to refine search results based on the given location.
     */
    public function location(?string $city = null, ?string $region = null, ?string $country = null): self
    {
        $this->city = $city;
        $this->region = $region;
        $this->country = $country;

        return $this;
    }

    /**
     * Determine if the web search uses the user's location.
     */
    public function hasLocation(): bool
    {
        return $this->city !== null
            || $this->region !== null
            || $this->country !== null;
    }
}
