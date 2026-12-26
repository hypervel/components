<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use DateTimeImmutable;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use SplObjectStorage;

use function count;
use function is_scalar;
use function iterator_to_array;
use function spl_object_id;
use function strlen;

class KeyComparator
{
    /**
     * Compare keys with optional completed-document alias targets.
     *
     * @param null|SplObjectStorage<Alias, null|Node> $aliases
     */
    public function __construct(
        private readonly ?SplObjectStorage $aliases = null,
        private readonly int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
    ) {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum comparison depth must be at least one.');
        }
    }

    /**
     * Resolve an alias only when the caller supplied its document context.
     */
    public function resolve(Node $node): Node
    {
        return $node instanceof Alias ? $this->aliases[$node] ?? $node : $node;
    }

    /**
     * Return a scalar identity without allowing PHP numeric-key coercion.
     */
    public function scalarKey(Scalar $node): string
    {
        $name = $node->definition->name();

        return strlen($name) . ':' . $name . ':' . $node->definition->canonicalKey($node->value);
    }

    /**
     * Determine whether a scalar's payload can safely remain indexed after insertion.
     */
    public function isStable(Scalar $node): bool
    {
        return $node->value === null || is_scalar($node->value)
            || $node->value instanceof BigInteger || $node->value instanceof DateTimeImmutable;
    }

    /**
     * Compare YAML keys without retaining traversal state between calls.
     */
    public function equals(Node $left, Node $right): bool
    {
        $active = [];
        $completed = [];

        return $this->compare($left, $right, $active, $completed, 1);
    }

    /**
     * Compare nodes by tag and value while bounding recursive key graphs.
     *
     * @param array<string, true> $active
     * @param array<string, true> $completed
     */
    private function compare(Node $left, Node $right, array &$active, array &$completed, int $depth): bool
    {
        if ($depth > $this->maxDepth) {
            throw new DepthLimitException('The maximum YAML comparison depth was exceeded.');
        }

        $left = $this->resolve($left);
        $right = $this->resolve($right);

        if ($left === $right) {
            return true;
        }

        if ($left instanceof Scalar || $right instanceof Scalar) {
            return $left instanceof Scalar && $right instanceof Scalar
                && $left->definition->name() === $right->definition->name()
                && $left->definition->canonicalKey($left->value) === $right->definition->canonicalKey($right->value);
        }

        if (! $left instanceof Collection || ! $right instanceof Collection
            || $left->definition->name() !== $right->definition->name()
            || count($left) !== count($right)) {
            return false;
        }

        $identity = spl_object_id($left) . ':' . spl_object_id($right);

        // Distinct cyclic graphs do not become equal merely by revisiting them.
        if (isset($active[$identity])) {
            return false;
        }

        // The same subgraph at a deeper occurrence still consumes that occurrence's depth budget.
        $completedKey = $identity . ':' . $depth;

        if (isset($completed[$completedKey])) {
            return true;
        }

        $active[$identity] = true;

        try {
            if ($left instanceof Sequence && $right instanceof Sequence) {
                foreach ($left as $index => $value) {
                    // @phpstan-ignore argument.type (the sequences were found to have the same length)
                    if (! $this->compare($value, $right->get($index), $active, $completed, $depth + 1)) {
                        return false;
                    }
                }

                $completed[$completedKey] = true;

                return true;
            }

            if (! $left instanceof Mapping || ! $right instanceof Mapping) {
                return false;
            }

            $remaining = iterator_to_array($right->pairs(), false);

            foreach ($left->pairs() as $pair) {
                foreach ($remaining as $index => $other) {
                    if ($this->compare($pair->key, $other->key, $active, $completed, $depth + 1)
                        && $this->compare($pair->value, $other->value, $active, $completed, $depth + 1)) {
                        unset($remaining[$index]);

                        continue 2;
                    }
                }

                return false;
            }

            $completed[$completedKey] = true;

            return true;
        } finally {
            unset($active[$identity]);
        }
    }
}
