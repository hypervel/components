<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\Collection;
use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\DocumentEnd;
use Hypervel\Yaml\Cst\FlowCollection;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\Token;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use SplObjectStorage;

class CopyContext
{
    /** @var SplObjectStorage<Node, Node> */
    public readonly SplObjectStorage $nodes;

    /** @var null|SplObjectStorage<CollectionItem|Token, CollectionItem|Token> */
    private ?SplObjectStorage $tokens = null;

    private ?KeyComparator $keyComparator = null;

    /**
     * Create identity tables for one bounded copy operation.
     */
    public function __construct(public readonly int $maxDepth = Yaml::DEFAULT_MAX_DEPTH)
    {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum node depth must be at least one.');
        }

        $this->nodes = new SplObjectStorage;
    }

    /**
     * Reject a traversal that exceeds the operation's depth limit.
     */
    public function ensureDepth(int $depth): void
    {
        if ($depth > $this->maxDepth) {
            throw new DepthLimitException('The maximum YAML node depth was exceeded.');
        }
    }

    /**
     * Share the copy operation's comparison limit across rebuilt mapping indexes.
     */
    public function keys(): KeyComparator
    {
        return $this->keyComparator ??= new KeyComparator(maxDepth: $this->maxDepth);
    }

    /**
     * Copy retained syntax without sharing mutable tokens between documents.
     *
     * @template T of Token|CollectionItem
     * @param T $token
     * @return T
     */
    public function copyToken(Token|CollectionItem $token, int $depth = 1): Token|CollectionItem
    {
        $this->ensureDepth($depth);
        $this->tokens ??= new SplObjectStorage;

        if (isset($this->tokens[$token])) {
            /** @var T */
            return $this->tokens[$token];
        }

        $copy = clone $token;
        $this->tokens[$token] = $copy;

        if ($copy instanceof Collection) {
            foreach ($copy->items as $index => $item) {
                $copy->items[$index] = $this->copyToken($item, $depth);
            }

            if ($copy instanceof FlowCollection) {
                $copy->start = $this->copyToken($copy->start, $depth);

                foreach ($copy->end as $index => $end) {
                    $copy->end[$index] = $this->copyToken($end, $depth);
                }
            }
        } elseif ($copy instanceof CollectionItem) {
            foreach ($copy->start as $index => $start) {
                $copy->start[$index] = $this->copyToken($start, $depth);
            }

            if ($copy->separator !== null) {
                foreach ($copy->separator as $index => $separator) {
                    $copy->separator[$index] = $this->copyToken($separator, $depth);
                }
            }

            if ($copy->key !== null) {
                $copy->key = $this->copyToken($copy->key, $depth + 1);
            }

            if ($copy->value !== null) {
                $copy->value = $this->copyToken($copy->value, $depth + 1);
            }
        } elseif ($copy instanceof Document) {
            foreach ($copy->start as $index => $start) {
                $copy->start[$index] = $this->copyToken($start, $depth);
            }

            if ($copy->value !== null) {
                $copy->value = $this->copyToken($copy->value, $depth);
            }

            foreach ($copy->end as $index => $end) {
                $copy->end[$index] = $this->copyToken($end, $depth);
            }
        } elseif ($copy instanceof FlowScalar || $copy instanceof DocumentEnd) {
            foreach ($copy->end as $index => $end) {
                $copy->end[$index] = $this->copyToken($end, $depth);
            }
        } elseif ($copy instanceof BlockScalar) {
            foreach ($copy->properties as $index => $property) {
                $copy->properties[$index] = $this->copyToken($property, $depth);
            }
        }

        return $copy;
    }
}
