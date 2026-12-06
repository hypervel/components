<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use SplObjectStorage;

use function mb_check_encoding;
use function preg_match;
use function sprintf;

class Anchors
{
    /** @var array<string, int> */
    private array $names = [];

    private int $nextIndex = 1;

    /**
     * Reserve explicit names across overlapping roots without counting nodes twice.
     *
     * @param iterable<Node> $roots
     */
    public function __construct(
        iterable $roots = [],
        private readonly int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
        private readonly Pair|Sequence|null $replacedIn = null,
        private readonly ?int $replacedIndex = null,
    ) {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum anchor traversal depth must be at least one.');
        }

        /** @var SplObjectStorage<Node, null> $seen */
        $seen = new SplObjectStorage;

        foreach ($roots as $root) {
            $this->collect($root, $seen, 1);
        }
    }

    /**
     * Reject names that cannot appear as YAML anchor or alias tokens.
     */
    public static function validateName(string $name): void
    {
        if ($name === '' || ! mb_check_encoding($name, 'UTF-8')
            || preg_match('/[\x00-\x20\x7f-\x84\x86-\x9f,\[\]{}\x{feff}\x{fffe}\x{ffff}]/u', $name) === 1) {
            throw new InvalidArgumentException('An anchor name must be nonempty YAML text without whitespace, control characters or flow delimiters.');
        }
    }

    /**
     * Choose an unused generated name for the current operation.
     */
    public function next(string $prefix = 'a'): string
    {
        self::validateName($prefix);

        do {
            $name = $prefix . $this->nextIndex++;
        } while (isset($this->names[$name]));

        $this->names[$name] = 1;

        return $name;
    }

    /**
     * Name an automatically referenced target without reusing another node's anchor.
     */
    public function nameFor(Scalar|Collection $node, string $prefix = 'a', ?string $name = null): string
    {
        if ($node->anchor === null) {
            if ($name !== null) {
                self::validateName($name);

                if (($this->names[$name] ?? 0) === 0) {
                    $this->names[$name] = 1;

                    return $node->anchor = $name;
                }

                $prefix = $name;
            }

            return $node->anchor = $this->next($prefix);
        }

        self::validateName($node->anchor);

        if (($this->names[$node->anchor] ?? 0) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Anchor "%s" belongs to more than one node. Give automatically referenced targets distinct anchors.',
                $node->anchor,
            ));
        }

        return $node->anchor;
    }

    /**
     * Visit each representation node once while respecting the shared depth definition.
     *
     * @param SplObjectStorage<Node, null> $seen
     */
    private function collect(Node $node, SplObjectStorage $seen, int $depth): void
    {
        if ($depth > $this->maxDepth) {
            throw new DepthLimitException('The maximum YAML anchor traversal depth was exceeded.');
        }

        if (isset($seen[$node])) {
            return;
        }

        $seen[$node] = null;

        if ($node instanceof Alias) {
            // Generated anchors must not silently give a dangling alias a new target.
            $this->names[$node->name] ??= 0;
        } elseif (($node instanceof Scalar || $node instanceof Collection) && $node->anchor !== null) {
            $this->names[$node->anchor] = ($this->names[$node->anchor] ?? 0) + 1;
        }

        if ($node instanceof Mapping) {
            foreach ($node->pairs() as $pair) {
                $this->collect($pair->key, $seen, $depth + 1);
                if ($pair !== $this->replacedIn) {
                    $this->collect($pair->value, $seen, $depth + 1);
                }
            }
        } elseif ($node instanceof Sequence) {
            foreach ($node as $index => $child) {
                if ($node !== $this->replacedIn || $index !== $this->replacedIndex) {
                    $this->collect($child, $seen, $depth + 1);
                }
            }
        }
    }
}
