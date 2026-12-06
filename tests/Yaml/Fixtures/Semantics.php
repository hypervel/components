<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Fixtures;

use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use LogicException;

use function bin2hex;
use function is_float;
use function is_nan;
use function pack;

class Semantics
{
    /**
     * Describe resolved values and graph structure without losing YAML key types.
     */
    public static function from(Node $node): array
    {
        if ($node instanceof Alias) {
            return ['alias', $node->name];
        }

        if ($node instanceof Scalar) {
            $value = is_float($node->value)
                ? 'f:' . (is_nan($node->value) ? 'nan' : bin2hex(pack('E', $node->value)))
                : $node->definition->canonicalKey($node->value);

            return ['scalar', $node->anchor, $node->definition->name(), $value];
        }

        if (! $node instanceof Mapping && ! $node instanceof Sequence) {
            throw new LogicException('Unexpected node: ' . $node::class);
        }

        $children = [];

        foreach ($node as $item) {
            $children[] = $node instanceof Mapping
                ? [static::from($item->key), static::from($item->value)]
                : static::from($item);
        }

        return [$node instanceof Mapping ? 'mapping' : 'sequence', $node->anchor, $node->definition->name(), $children];
    }
}
