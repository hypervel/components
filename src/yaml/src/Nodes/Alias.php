<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Document;
use Hypervel\Yaml\Yaml;

class Alias extends Node
{
    /**
     * Reference the last preceding anchor with this name in the owning document.
     */
    public function __construct(public string $name)
    {
    }

    /**
     * Resolve this occurrence against the document's current anchor order.
     */
    public function resolve(Document $document, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): ?Node
    {
        return (new Aliases($document->value, $maxDepth))->targets[$this] ?? null;
    }
}
