<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Hypervel\Yaml\Nodes\OrderedMap;

class OrderedMapTag extends PairsTag
{
    protected const bool UNIQUE_KEYS = true;

    /**
     * Return the standard ordered-map tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:omap';
    }

    /**
     * Represent an ordered map as a sequence of distinct-key mapping rows.
     *
     * @return class-string<OrderedMap>
     */
    public function nodeClass(): string
    {
        return OrderedMap::class;
    }
}
