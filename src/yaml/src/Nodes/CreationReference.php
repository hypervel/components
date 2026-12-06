<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

class CreationReference
{
    public Scalar|Collection|null $node = null;

    /** @var list<Alias> */
    public array $aliases = [];
}
