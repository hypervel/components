<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Closure;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Set;

class SetTag extends CollectionTag
{
    /**
     * Return the standard set tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:set';
    }

    /**
     * Retain set members as mapping keys with their original null value nodes.
     *
     * @return class-string<Set>
     */
    public function nodeClass(): string
    {
        return Set::class;
    }

    /**
     * Require null values without discarding anchors, aliases or invalid source nodes.
     *
     * @param Closure(Node, string, string): void $onError
     */
    public function validate(Collection $node, Closure $onError, KeyComparator $keys): void
    {
        if (! $node instanceof Mapping) {
            $onError($node, 'A YAML set must be a mapping.', 'TAG_RESOLVE_FAILED');

            return;
        }

        foreach ($node->pairs() as $pair) {
            $value = $keys->resolve($pair->value);

            // Alias-dependent checks run after the complete document has been composed.
            if ($value instanceof Alias) {
                continue;
            }

            if (! $value instanceof Scalar || $value->value !== null
                || $value->definition->name() !== 'tag:yaml.org,2002:null') {
                $onError($pair->value, 'A YAML set may only contain null mapping values.', 'TAG_RESOLVE_FAILED');
            }
        }
    }
}
