<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Events;

class PublishingStubs
{
    use Dispatchable;

    /**
     * The stubs being published.
     *
     * @var array<string, string>
     */
    public array $stubs = [];

    /**
     * Create a new event instance.
     *
     * @param array<string, string> $stubs
     */
    public function __construct(array $stubs)
    {
        $this->stubs = $stubs;
    }

    /**
     * Add a new stub to be published.
     *
     * @return $this
     */
    public function add(string $path, string $name): static
    {
        $this->stubs[$path] = $name;

        return $this;
    }
}
