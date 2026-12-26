<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Closure;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Visitor;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;

use function array_key_last;
use function array_pop;
use function count;
use function is_int;
use function iterator_to_array;

class VisitContext
{
    /** @var list<Document|Node|Pair> */
    private array $path;

    /**
     * Own traversal state for one document visit.
     *
     * @param Closure(null|int|string, Node|Pair, list<Document|Node|Pair>): (null|int|Node|Pair|VisitAction)|Visitor $visitor
     */
    public function __construct(
        private readonly Document $document,
        private readonly Closure|Visitor $visitor,
        private readonly int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
    ) {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum visitor depth must be at least one.');
        }

        $this->path = [$document];
    }

    /**
     * Visit the root and apply root removal without losing the document object.
     */
    public function visit(): void
    {
        $root = $this->document->value;

        if ($this->walk(null, $root, 1) === VisitAction::Remove) {
            $this->document->forget([]);
        }
    }

    /**
     * Visit one occurrence and route replacements through its current owner.
     */
    private function walk(string|int|null $key, Node|Pair &$node, int $depth): VisitAction|int|null
    {
        if ($depth > $this->maxDepth) {
            throw new DepthLimitException('The maximum YAML visitor depth was exceeded.');
        }

        while (true) {
            $control = $this->visitor instanceof Closure
                ? ($this->visitor)($key, $node, $this->path)
                : $this->visitor->visit($key, $node, $this->path);

            if ($control === $node) {
                $control = null;

                break;
            }

            if ($control instanceof Node || $control instanceof Pair) {
                $this->replace($key, $node, $control);
            } else {
                break;
            }
        }

        if ($control instanceof VisitAction) {
            return $control;
        }

        if ($node instanceof Mapping) {
            $this->path[] = $node;
            $entries = iterator_to_array($node->pairs());
            $length = count($entries);

            for ($index = 0; $index < $length; ++$index) {
                if (! isset($entries[$index])) {
                    continue;
                }

                $next = $this->walk($index, $entries[$index], $depth);

                if ($next === VisitAction::Stop) {
                    return $next;
                }

                if ($next === VisitAction::Remove) {
                    // @phpstan-ignore property.notFound (a mapping's entries are pairs)
                    $node->forget($entries[$index]->key, $this->maxDepth);
                    unset($entries[$index]);
                } elseif (is_int($next)) {
                    $index = $this->nextIndex($next) - 1;
                }
            }

            array_pop($this->path);
        } elseif ($node instanceof Sequence) {
            $this->path[] = $node;

            for ($index = 0; $index < count($node); ++$index) {
                $child = $node->get($index);
                // @phpstan-ignore argument.type (the index is below the sequence's count)
                $next = $this->walk($index, $child, $depth + 1);

                if ($next === VisitAction::Stop) {
                    return $next;
                }

                if ($next === VisitAction::Remove) {
                    $node->forget($index);
                    --$index;
                } elseif (is_int($next)) {
                    $index = $this->nextIndex($next) - 1;
                }
            }

            array_pop($this->path);
        } elseif ($node instanceof Pair) {
            $this->path[] = $node;
            $position = array_key_last($this->path);
            $child = $node->key;
            $next = $this->walk('key', $child, $depth + 1);

            if ($next === VisitAction::Stop) {
                return $next;
            }

            if ($next === VisitAction::Remove) {
                $this->replace('key', $child, $this->document->createNode(null));
            }

            // Replacing an indexed key also replaces its owning Pair.
            /** @var Pair $node */
            // @phpstan-ignore parameterByRef.type (The refreshed ancestry slot is still the owning Pair.)
            $node = $this->path[$position];
            $child = $node->value;
            $next = $this->walk('value', $child, $depth + 1);

            if ($next === VisitAction::Stop) {
                return $next;
            }

            if ($next === VisitAction::Remove) {
                $node->value = $this->document->createNode(null);
            }

            array_pop($this->path);
        }

        return $control;
    }

    /**
     * Replace a node or pair without bypassing mapping-key ownership.
     */
    private function replace(string|int|null $key, Node|Pair &$node, Node|Pair $replacement): void
    {
        $position = count($this->path) - 1;
        $parent = $this->path[$position];

        if ($parent instanceof Mapping) {
            if (! $replacement instanceof Pair) {
                throw new InvalidArgumentException('A mapping entry must be replaced with a Pair.');
            }

            // @phpstan-ignore property.notFound (a mapping's entries are pairs)
            if ($node->key !== $replacement->key) {
                // @phpstan-ignore property.notFound (a mapping's entries are pairs)
                $parent->replaceKey($node->key, $replacement->key, $this->maxDepth);
            }

            $parent->setPair($replacement, $this->maxDepth);
        } else {
            if (! $replacement instanceof Node) {
                throw new InvalidArgumentException('A YAML node cannot be replaced with a Pair.');
            }

            if ($parent instanceof Document) {
                $parent->value = $replacement;
            } elseif ($parent instanceof Sequence) {
                // @phpstan-ignore argument.type (a sequence child is identified by its index)
                $parent->set($key, $replacement);
            } elseif ($parent instanceof Pair) {
                if ($key === 'key') {
                    /** @var Mapping $mapping */
                    $mapping = $this->path[$position - 1];
                    $mapping->replaceKey($parent->key, $replacement, $this->maxDepth);
                    // @phpstan-ignore assign.propertyType (a visited node has a parent and replaceKey just stored the pair)
                    $this->path[$position] = $mapping->getPair($replacement, $this->maxDepth);
                } else {
                    $parent->value = $replacement;
                }
            }
        }

        $node = $replacement;
    }

    /**
     * Reject a sibling jump before it can address a negative collection slot.
     */
    private function nextIndex(int $index): int
    {
        if ($index < 0) {
            throw new InvalidArgumentException('The next visitor index cannot be negative.');
        }

        return $index;
    }
}
