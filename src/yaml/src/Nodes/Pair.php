<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Yaml;

class Pair
{
    public ?CollectionItem $sourceToken = null;

    /**
     * Create a mapping entry whose key can only be replaced through its owner.
     */
    public function __construct(public private(set) Node $key, public Node $value)
    {
    }

    /**
     * Create a replacement entry without changing a key held by a mapping index.
     */
    public function withKey(Node $key): static
    {
        $copy = clone $this;
        $copy->key = $key;

        return $copy;
    }

    /**
     * Copy the entry and its owned nodes within one identity context.
     */
    public function copy(int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        return $this->copyUsing(new CopyContext($maxDepth));
    }

    /**
     * Copy an entry without counting the pair itself as a YAML node level.
     */
    public function copyUsing(CopyContext $context, int $depth = 0): static
    {
        $copy = clone $this;
        $copy->key = $this->key->copyUsing($context, $depth + 1);
        $copy->value = $this->value->copyUsing($context, $depth + 1);

        if ($this->sourceToken !== null) {
            $copy->sourceToken = $context->copyToken($this->sourceToken, $depth);
        }

        return $copy;
    }

    /**
     * Restrict native cloning to the explicit copy and replacement paths.
     */
    private function __clone(): void
    {
    }
}
