<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Closure;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Scalar as ScalarNode;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use SplObjectStorage;

use function sprintf;

class Aliases
{
    /** @var SplObjectStorage<Alias, null|Node> */
    public readonly SplObjectStorage $targets;

    /** @var SplObjectStorage<Node, int> Counts include the initial occurrence; unlisted nodes occur once. */
    public readonly SplObjectStorage $referenceCounts;

    /** @var list<Collection> */
    private array $collections = [];

    /** @var Closure(Node, string, string): void */
    private readonly Closure $onError;

    /**
     * Resolve alias occurrences against preceding anchors in the completed graph.
     *
     * @param null|Closure(Node, string, string): void $onError
     */
    public function __construct(Node $root, private readonly int $maxDepth = Yaml::DEFAULT_MAX_DEPTH, ?Closure $onError = null)
    {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum alias traversal depth must be at least one.');
        }

        $this->onError = $onError ?? static function (Node $node, string $message, string $code): never {
            throw new InvalidArgumentException($message);
        };
        /** @var SplObjectStorage<Alias, null|Node> $targets */
        $targets = new SplObjectStorage;
        $this->targets = $targets;
        /** @var SplObjectStorage<Node, int> $referenceCounts */
        $referenceCounts = new SplObjectStorage;
        $this->referenceCounts = $referenceCounts;
        $names = [];
        /** @var SplObjectStorage<Node, null> $seen */
        $seen = new SplObjectStorage;
        $this->collect($root, $names, $seen, $targets, 1);
    }

    /**
     * Validate mapping identity and collection tags after every alias target is known.
     */
    public function validate(): void
    {
        $keys = new KeyComparator($this->targets, $this->maxDepth);

        foreach ($this->collections as $collection) {
            if ($collection instanceof Mapping) {
                $index = new KeyIndex;

                foreach ($collection->pairs() as $position => $pair) {
                    if ($index->add($pair->key, $position, $keys) !== null) {
                        ($this->onError)($pair->key, 'Mapping keys must be unique.', 'DUPLICATE_KEY');
                    }
                }
            }

            $collection->definition->validate($collection, $this->onError, $keys);
        }
    }

    /**
     * Bind aliases in source order without revisiting shared representation nodes.
     *
     * @param array<string, Collection|ScalarNode> $names
     * @param SplObjectStorage<Node, null> $seen
     * @param SplObjectStorage<Alias, null|Node> $targets
     */
    private function collect(Node $node, array &$names, SplObjectStorage $seen, SplObjectStorage $targets, int $depth): void
    {
        if ($depth > $this->maxDepth) {
            throw new DepthLimitException('The maximum YAML alias traversal depth was exceeded.');
        }

        if ($node instanceof Alias) {
            $target = $names[$node->name] ?? null;

            if (isset($targets[$node])) {
                if ($targets[$node] !== $target) {
                    ($this->onError)($node, 'A shared alias has conflicting targets. Use distinct Alias nodes for these occurrences.', 'BAD_ALIAS');
                }
            } else {
                $targets[$node] = $target;

                if ($target === null) {
                    ($this->onError)($node, sprintf('Alias "%s" has no preceding anchor.', $node->name), 'BAD_ALIAS');
                }
            }

            if ($target !== null) {
                $this->countReference($target);
            }

            return;
        }

        if (isset($seen[$node])) {
            $this->countReference($node);

            return;
        }

        $seen[$node] = null;

        if ($node instanceof ScalarNode || $node instanceof Collection) {
            if ($node->anchor !== null) {
                $names[$node->anchor] = $node;
            }
        }

        if ($node instanceof Collection) {
            $this->collections[] = $node;
        }

        if ($node instanceof Mapping) {
            foreach ($node->pairs() as $pair) {
                $this->collect($pair->key, $names, $seen, $targets, $depth + 1);
                $this->collect($pair->value, $names, $seen, $targets, $depth + 1);
            }
        } elseif ($node instanceof Sequence) {
            foreach ($node as $child) {
                $this->collect($child, $names, $seen, $targets, $depth + 1);
            }
        }
    }

    /**
     * Count repeated targets without retaining entries for ordinary unique nodes.
     */
    private function countReference(Node $node): void
    {
        $this->referenceCounts[$node] = ($this->referenceCounts[$node] ?? 1) + 1;
    }
}
