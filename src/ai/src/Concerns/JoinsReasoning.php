<?php

declare(strict_types=1);

namespace Hypervel\Ai\Concerns;

use Hypervel\Support\Collection;

use function trim;

trait JoinsReasoning
{
    /**
     * Join reasoning blocks, separating each block with a blank line.
     *
     * @param iterable<int, string> $blocks
     */
    protected static function joinReasoning(iterable $blocks): string
    {
        return (new Collection($blocks))
            ->filter(fn (string $block): bool => trim($block) !== '')
            ->implode("\n\n");
    }
}
