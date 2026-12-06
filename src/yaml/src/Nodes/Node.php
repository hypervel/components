<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Cst\Token;
use Hypervel\Yaml\Yaml;

abstract class Node
{
    public ?string $comment = null;

    public ?string $commentBefore = null;

    public bool $spaceBefore = false;

    /** @var null|array{int, int, int} Original UTF-8 byte offsets: start, value end, trailing trivia end. */
    public ?array $range = null;

    public ?Token $sourceToken = null;

    /**
     * Copy the node and its library-owned state without duplicating shared nodes.
     */
    public function copy(int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        return $this->copyUsing(new CopyContext($maxDepth));
    }

    /**
     * Copy a node within the current operation's identity and depth context.
     */
    public function copyUsing(CopyContext $context, int $depth = 1): static
    {
        $context->ensureDepth($depth);

        if (isset($context->nodes[$this])) {
            /** @var static */
            return $context->nodes[$this];
        }

        $copy = $this->shallowCopy();
        // @phpstan-ignore assign.propertyProtectedSet (Offset assignment mutates the storage, not its readonly property.)
        $context->nodes[$this] = $copy;
        $copy->copyState($context, $depth);

        return $copy;
    }

    /**
     * Copy mutable metadata and allow subclasses to copy their owned children.
     */
    protected function copyState(CopyContext $context, int $depth): void
    {
        if ($this->sourceToken !== null) {
            $this->sourceToken = $context->copyToken($this->sourceToken);
        }
    }

    /**
     * Clone from the declaring scope for controlled node replacement and copying.
     */
    protected function shallowCopy(): static
    {
        return clone $this;
    }

    /**
     * Restrict native cloning to the explicit copy and replacement paths.
     */
    private function __clone(): void
    {
    }
}
