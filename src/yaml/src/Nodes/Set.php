<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Yaml;

class Set extends Mapping
{
    protected const string TAG = 'tag:yaml.org,2002:set';

    /**
     * Add a member using the schema's null definition for its mapping value.
     */
    public function add(mixed $value, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        return $this->set($value, new Scalar(null, $this->schema->scalar('!!null'), $this->schema), $maxDepth);
    }
}
