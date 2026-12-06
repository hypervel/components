<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Generator;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use IteratorAggregate;
use OutOfBoundsException;

use function array_key_last;
use function count;

/** @implements IteratorAggregate<int, Pair> */
class Mapping extends Collection implements IteratorAggregate
{
    protected const string TAG = 'tag:yaml.org,2002:map';

    /** @var array<int, Pair> */
    protected array $entries = [];

    protected KeyIndex $index;

    /**
     * Construct an ordered mapping from explicit entries.
     *
     * @param list<Pair> $items
     */
    public function __construct(Schema $schema, array $items = [], ?CollectionTag $definition = null, ?string $tag = null, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH)
    {
        parent::__construct($schema, $definition ?? $schema->collection(static::TAG), $tag);

        $this->index = new KeyIndex;

        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum comparison depth must be at least one.');
        }

        $keys = $items === [] ? null : new KeyComparator(maxDepth: $maxDepth);

        foreach ($items as $pair) {
            if ($this->appendParsedPair($pair, $keys) !== null) {
                throw new InvalidArgumentException('Mapping keys must be unique.');
            }
        }
    }

    /**
     * Return the number of mapping entries.
     */
    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * Iterate over entries without exposing the mapping's internal positions.
     *
     * @return Generator<int, Pair>
     */
    public function getIterator(): Generator
    {
        return $this->pairs();
    }

    /**
     * Yield pairs in their original insertion order.
     *
     * @return Generator<int, Pair>
     */
    public function pairs(): Generator
    {
        foreach ($this->entries as $pair) {
            yield $pair;
        }
    }

    /**
     * Find a mapping entry using YAML key identity rather than PHP key coercion.
     */
    public function getPair(mixed $key, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): ?Pair
    {
        $keys = new KeyComparator(maxDepth: $maxDepth);
        $node = $key instanceof Node ? $key : (new CreateContext($this->schema, new CreateOptions(aliasDuplicateObjects: false, maxDepth: $maxDepth)))->create($key);
        $index = $this->index->find($node, $keys);

        return $index === null ? null : $this->entries[$index];
    }

    /**
     * Return the node stored at a single key without interpreting dots as paths.
     */
    public function get(mixed $key, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): ?Node
    {
        return $this->getPair($key, $maxDepth)?->value;
    }

    /**
     * Determine whether a key exists, including keys with null scalar values.
     */
    public function has(mixed $key, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): bool
    {
        return $this->getPair($key, $maxDepth) !== null;
    }

    /**
     * Set a value while retaining an existing key and compatible scalar presentation.
     */
    public function set(mixed $key, mixed $value, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $keys = new KeyComparator(maxDepth: $maxDepth);
        $options = null;
        $key = $key instanceof Node ? $key
            : (new CreateContext($this->schema, $options = new CreateOptions(aliasDuplicateObjects: false, maxDepth: $maxDepth)))->create($key);
        $index = $this->index->find($key, $keys);
        $previous = $index === null ? null : $this->entries[$index];

        $value = $value instanceof Node ? $value
            : (new CreateContext($this->schema, $options ?? new CreateOptions(aliasDuplicateObjects: false, maxDepth: $maxDepth)))->replace($previous?->value, $value);

        if ($previous !== null) {
            $previous->value = $value;
        } else {
            $this->appendParsedPair(new Pair($key, $value), $keys);
        }

        return $this;
    }

    /**
     * Install a complete entry, including its key and presentation metadata.
     */
    public function setPair(Pair $pair, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $keys = new KeyComparator(maxDepth: $maxDepth);
        $index = $this->index->find($pair->key, $keys);

        if ($index === null) {
            $this->appendParsedPair($pair, $keys);
        } else {
            $this->index->forget($this->entries[$index]->key, $index, $keys);
            $this->index->add($pair->key, $index, $keys);
            $this->entries[$index] = $pair;
        }

        return $this;
    }

    /**
     * Replace a key without changing its position or mutating a shared key node.
     */
    public function replaceKey(mixed $key, mixed $replacement, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $keys = new KeyComparator(maxDepth: $maxDepth);
        $options = null;
        $key = $key instanceof Node ? $key : (new CreateContext($this->schema, $options = new CreateOptions(aliasDuplicateObjects: false, maxDepth: $maxDepth)))->create($key);
        $index = $this->index->find($key, $keys);

        if ($index === null) {
            throw new OutOfBoundsException('The mapping key does not exist.');
        }

        $replacement = $replacement instanceof Node ? $replacement
            : (new CreateContext($this->schema, $options ?? new CreateOptions(aliasDuplicateObjects: false, maxDepth: $maxDepth)))->create($replacement);
        $duplicate = $this->index->find($replacement, $keys);

        if ($duplicate !== null && $duplicate !== $index) {
            throw new InvalidArgumentException('Mapping keys must be unique.');
        }

        $pair = $this->entries[$index];
        $this->index->forget($pair->key, $index, $keys);
        $this->index->add($replacement, $index, $keys);
        $this->entries[$index] = $pair->withKey($replacement);

        return $this;
    }

    /**
     * Remove an entry without rebuilding the remaining scalar-key index.
     */
    public function forget(mixed $key, int $maxDepth = Yaml::DEFAULT_MAX_DEPTH): static
    {
        $keys = new KeyComparator(maxDepth: $maxDepth);
        $key = $key instanceof Node ? $key : (new CreateContext($this->schema, new CreateOptions(aliasDuplicateObjects: false, maxDepth: $maxDepth)))->create($key);
        $index = $this->index->find($key, $keys);

        if ($index !== null) {
            $this->index->forget($this->entries[$index]->key, $index, $keys);
            unset($this->entries[$index]);
        }

        return $this;
    }

    /**
     * Retain an invalid duplicate for diagnostics while returning its earlier entry.
     *
     * @internal
     */
    public function appendParsedPair(Pair $pair, KeyComparator $keys): ?Pair
    {
        $position = $this->entries === [] ? 0 : array_key_last($this->entries) + 1;
        $duplicate = $this->index->add($pair->key, $position, $keys);
        $this->entries[$position] = $pair;

        return $duplicate === null ? null : $this->entries[$duplicate];
    }

    /**
     * Copy entries and rebuild the index against the copied key nodes.
     */
    protected function copyState(CopyContext $context, int $depth): void
    {
        parent::copyState($context, $depth);

        $this->index = new KeyIndex;

        foreach ($this->entries as $position => $pair) {
            $this->entries[$position] = $pair->copyUsing($context, $depth);
            $this->index->add($this->entries[$position]->key, $position, $context->keys());
        }
    }
}
