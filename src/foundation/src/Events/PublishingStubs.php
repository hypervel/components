<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Events;

use function basename;
use function Hypervel\Filesystem\glob_paths;
use function Hypervel\Filesystem\glob_quote;

class PublishingStubs
{
    use Dispatchable;

    /** @param array<string, string> $stubs */
    public function __construct(public array $stubs = [])
    {
    }

    public function addDirectory(string $directory): void
    {
        foreach (glob_paths(glob_quote($directory) . '/*.stub') as $path) {
            $this->add($path, basename($path));
        }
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
