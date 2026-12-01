<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\OrderedMap;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Pairs;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;

class Visitor
{
    /**
     * Dispatch to the most specific node or pair method.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visit(string|int|null $key, Node|Pair $node, array $path): Node|Pair|VisitAction|int|null
    {
        return match (true) {
            $node instanceof Set => $this->visitSet($key, $node, $path),
            $node instanceof Mapping => $this->visitMapping($key, $node, $path),
            $node instanceof OrderedMap => $this->visitOrderedMap($key, $node, $path),
            $node instanceof Pairs => $this->visitPairs($key, $node, $path),
            $node instanceof Sequence => $this->visitSequence($key, $node, $path),
            $node instanceof Scalar => $this->visitScalar($key, $node, $path),
            $node instanceof Alias => $this->visitAlias($key, $node, $path),
            $node instanceof Pair => $this->visitPair($key, $node, $path),
            default => $this->visitNode($key, $node, $path),
        };
    }

    /**
     * Visit a set using the mapping handler by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitSet(string|int|null $key, Set $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitMapping($key, $node, $path);
    }

    /**
     * Visit a mapping using the collection handler by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitMapping(string|int|null $key, Mapping $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitCollection($key, $node, $path);
    }

    /**
     * Visit an ordered map through its sequence representation by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitOrderedMap(string|int|null $key, OrderedMap $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitSequence($key, $node, $path);
    }

    /**
     * Visit pairs through their sequence representation by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitPairs(string|int|null $key, Pairs $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitSequence($key, $node, $path);
    }

    /**
     * Visit a sequence using the collection handler by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitSequence(string|int|null $key, Sequence $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitCollection($key, $node, $path);
    }

    /**
     * Visit a collection using the value handler by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitCollection(string|int|null $key, Collection $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitValue($key, $node, $path);
    }

    /**
     * Visit a scalar using the value handler by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitScalar(string|int|null $key, Scalar $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitValue($key, $node, $path);
    }

    /**
     * Visit a value using the node handler by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitValue(string|int|null $key, Scalar|Collection $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitNode($key, $node, $path);
    }

    /**
     * Visit an alias without following its target.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitAlias(string|int|null $key, Alias $node, array $path): Node|Pair|VisitAction|int|null
    {
        return $this->visitNode($key, $node, $path);
    }

    /**
     * Continue traversal when no more specific node handler is provided.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitNode(string|int|null $key, Node $node, array $path): Node|Pair|VisitAction|int|null
    {
        return null;
    }

    /**
     * Continue traversal of a mapping entry by default.
     *
     * @param list<Document|Node|Pair> $path
     */
    public function visitPair(string|int|null $key, Pair $node, array $path): Node|Pair|VisitAction|int|null
    {
        return null;
    }
}
