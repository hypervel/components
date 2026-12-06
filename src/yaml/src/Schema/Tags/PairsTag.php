<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags;

use Closure;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\KeyIndex;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Pairs;
use Hypervel\Yaml\Nodes\Sequence;

use function count;

class PairsTag extends CollectionTag
{
    protected const bool UNIQUE_KEYS = false;

    /**
     * Return the standard pairs tag name.
     */
    public function name(): string
    {
        return 'tag:yaml.org,2002:pairs';
    }

    /**
     * Retain pair rows as a sequence of single-entry mappings.
     *
     * @return class-string<Sequence>
     */
    public function nodeClass(): string
    {
        return Pairs::class;
    }

    /**
     * Validate row shapes and ordered-map uniqueness using the same key rules as mappings.
     *
     * @param Closure(Node, string, string): void $onError
     */
    public function validate(Collection $node, Closure $onError, KeyComparator $keys): void
    {
        if (! $node instanceof Sequence) {
            $onError($node, 'This YAML tag requires a sequence of single-entry mappings.', 'TAG_RESOLVE_FAILED');

            return;
        }

        $index = static::UNIQUE_KEYS ? new KeyIndex : null;

        foreach ($node as $position => $row) {
            $pair = $this->rowPair($row, $onError, $keys);

            if ($pair !== null && $index?->add($pair->key, $position, $keys) !== null) {
                $onError($row instanceof Alias ? $row : $pair->key, 'Ordered map keys must be unique.', 'DUPLICATE_KEY');
            }
        }
    }

    /**
     * Inspect a row without replacing its mapping or losing its metadata.
     *
     * @param Closure(Node, string, string): void $onError
     */
    protected function rowPair(Node $row, Closure $onError, KeyComparator $keys): ?Pair
    {
        $resolved = $keys->resolve($row);

        if ($resolved instanceof Alias) {
            return null;
        }

        if (! $resolved instanceof Mapping || count($resolved) !== 1) {
            $onError($row, 'Each YAML pair must be a single-entry mapping.', 'TAG_RESOLVE_FAILED');

            return null;
        }

        return $resolved->pairs()->current();
    }
}
