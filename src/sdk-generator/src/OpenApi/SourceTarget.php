<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

readonly class SourceTarget
{
    /**
     * Pair a consumed node with its current address, independently of provenance.
     */
    public function __construct(
        public SourceNode $node,
        public SourceAddress $address,
    ) {
    }

    /**
     * Locate a child in the patched tree without changing its diagnostic location.
     */
    public function get(int|string $key): ?self
    {
        $child = $this->node->get($key);

        return $child === null ? null : new self($child, $this->address->child($key));
    }
}
