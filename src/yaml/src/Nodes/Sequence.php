<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use ArrayIterator;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use InvalidArgumentException;
use IteratorAggregate;
use OutOfBoundsException;

use function array_splice;
use function array_values;
use function count;

/** @implements IteratorAggregate<int, Node> */
class Sequence extends Collection implements IteratorAggregate
{
    protected const string TAG = 'tag:yaml.org,2002:seq';

    /** @var list<Node> */
    protected array $items;

    /**
     * Construct a sequence from its representation nodes.
     *
     * @param list<Node> $items
     */
    public function __construct(Schema $schema, array $items = [], ?CollectionTag $definition = null, ?string $tag = null)
    {
        parent::__construct($schema, $definition ?? $schema->collection(static::TAG), $tag);

        $this->items = array_values($items);
    }

    /**
     * Return the number of sequence entries.
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Iterate over nodes in sequence order.
     *
     * @return ArrayIterator<int, Node>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->items);
    }

    /**
     * Return an entry, counting negative indexes from the end.
     */
    public function get(int $index): ?Node
    {
        return $this->items[$index < 0 ? count($this->items) + $index : $index] ?? null;
    }

    /**
     * Determine whether an index exists, including entries containing null scalars.
     */
    public function has(int $index): bool
    {
        return $this->get($index) !== null;
    }

    /**
     * Replace an entry or append immediately after the last entry.
     */
    public function set(int $index, mixed $value): static
    {
        $length = count($this->items);
        $index = $index < 0 ? $length + $index : $index;

        if ($index < 0 || $index > $length) {
            throw new OutOfBoundsException('The sequence index is outside its entries.');
        }

        if (! $value instanceof Node) {
            $context = new CreateContext($this->schema, new CreateOptions(aliasDuplicateObjects: false));
            $value = $context->replace($this->items[$index] ?? null, $value);
        }

        // @phpstan-ignore assign.propertyType (the index is within or at the end of the list)
        $this->items[$index] = $value;

        return $this;
    }

    /**
     * Append native values or explicit nodes.
     */
    public function push(mixed ...$values): static
    {
        foreach ($this->createNodes($values) as $node) {
            $this->items[] = $node;
        }

        return $this;
    }

    /**
     * Remove or replace a range while retaining dense sequence indexes.
     *
     * @return list<Node>
     */
    public function splice(int $offset, ?int $length = null, mixed ...$values): array
    {
        if ($length !== null && $length < 0) {
            throw new InvalidArgumentException('The number of sequence entries to remove cannot be negative.');
        }

        return array_splice($this->items, $offset, $length, $this->createNodes($values));
    }

    /**
     * Remove one entry and close the resulting gap.
     */
    public function forget(int $index): static
    {
        if ($this->has($index)) {
            array_splice($this->items, $index, 1);
        }

        return $this;
    }

    /**
     * Construct all incoming siblings before installing them in the sequence.
     *
     * @param array<int|string, mixed> $values
     * @return array<int|string, Node>
     */
    protected function createNodes(array $values): array
    {
        $context = null;

        foreach ($values as $index => $value) {
            if (! $value instanceof Node) {
                $values[$index] = ($context ??= new CreateContext($this->schema, new CreateOptions(aliasDuplicateObjects: false)))->create($value);
            }
        }

        /** @var array<int|string, Node> $values */
        return $values;
    }

    /**
     * Copy children through the document's shared identity table.
     */
    protected function copyState(CopyContext $context, int $depth): void
    {
        parent::copyState($context, $depth);

        foreach ($this->items as $index => $node) {
            $this->items[$index] = $node->copyUsing($context, $depth + 1);
        }
    }
}
