<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

class BlockCollection extends Collection
{
    /**
     * Reconstruct a block mapping or sequence.
     */
    public function toSource(): string
    {
        return $this->itemsToSource();
    }
}
