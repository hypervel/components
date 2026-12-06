<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Countable;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\CollectionTag;

abstract class Collection extends Node implements Countable
{
    public ?string $anchor = null;

    public ?bool $flow = null;

    /**
     * Keep collection meaning separate from editable presentation metadata.
     */
    public function __construct(
        public readonly Schema $schema,
        public readonly CollectionTag $definition,
        public ?string $tag = null,
    ) {
    }
}
