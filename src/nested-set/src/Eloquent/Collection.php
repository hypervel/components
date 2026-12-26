<?php

declare(strict_types=1);

namespace Hypervel\NestedSet\Eloquent;

use Hypervel\Database\Eloquent\Collection as BaseCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\NestedSet\NestedSet;
use InvalidArgumentException;
use LogicException;

use function array_key_exists;
use function array_pop;
use function count;
use function sprintf;

/**
 * @template TKey of array-key
 * @template TModel of Model
 *
 * @extends BaseCollection<TKey, TModel>
 */
class Collection extends BaseCollection
{
    /**
     * Fill `parent` and `children` relationships for every node in the collection.
     * Replaces children and in-collection parents, and keeps loaded parents
     * outside the collection.
     */
    public function linkNodes(): static
    {
        if ($this->isEmpty()) {
            return $this;
        }

        [$groupedNodes, $roots] = $this->groupNodesByParent();

        return $this->linkNodesFromGroups($groupedNodes, $roots);
    }

    /**
     * Fill relations from nodes grouped by their parent IDs.
     *
     * @param array<array-key, list<TModel>> $groupedNodes
     * @param list<TModel> $roots
     */
    protected function linkNodesFromGroups(array $groupedNodes, array $roots): static
    {
        foreach ($this->items as $node) {
            $parentId = $node->getParentId(); /* @phpstan-ignore method.notFound (HasNode method; a template bound cannot name a trait) */

            if ($parentId === null) {
                $node->setRelation('parent', null);
            }

            $children = $this->nodesForParent($groupedNodes, $roots, $node->getKey());

            if ($children !== []) {
                $parent = clone $node;

                // Detach relations from the parent stub so the child->parent
                // reference can't re-enter the tree and cause infinite
                // recursion when serializing (e.g. toJson()).
                $parent->setRelations([]);

                foreach ($children as $child) {
                    $child->setRelation('parent', $parent);
                }
            }

            $node->setRelation('children', $node->newCollection($children));
        }

        return $this;
    }

    /**
     * Build a tree from a list of nodes. Each item will have set children relation.
     * To successfully build tree "id", "_lft" and "parent_id" keys must present.
     * If `$root` is provided, the tree will contain only descendants of that node.
     *
     * @return static<int, TModel>
     */
    public function toTree(Model|int|string|false|null $root = false): static
    {
        if ($this->isEmpty()) {
            return new static;
        }

        [$groupedNodes, $roots] = $this->groupNodesByParent();

        $this->linkNodesFromGroups($groupedNodes, $roots);

        return new static($this->nodesForParent(
            $groupedNodes,
            $roots,
            $this->getRootNodeId($root),
        ));
    }

    /**
     * Resolve the parent key used as the collection root.
     */
    protected function getRootNodeId(Model|int|string|false|null $root = false): int|string|null
    {
        if ($root instanceof Model) {
            if (! NestedSet::isNode($root)) {
                throw new InvalidArgumentException(sprintf(
                    'Model [%s] must be node.',
                    $root::class,
                ));
            }

            if (! isset($root->getAttributes()[$root->getKeyName()])) {
                throw new LogicException(sprintf(
                    'Nested set tree building for [%s] requires the [%s] column on the supplied root.',
                    $root::class,
                    $root->getKeyName(),
                ));
            }

            return $root->getKey();
        }

        if ($root !== false) {
            return $root;
        }

        // If root node is not specified we take parent id of node with
        // least lft value as root node id.
        $leastValue = PHP_INT_MAX;
        $rootNodeId = null;

        foreach ($this->items as $node) {
            $lftName = $node->getLftName(); /* @phpstan-ignore method.notFound (HasNode method; a template bound cannot name a trait) */

            if (! array_key_exists($lftName, $node->getAttributes())) {
                throw new LogicException(sprintf(
                    'Nested set tree building for [%s] requires the [%s] column in the projection.',
                    $node::class,
                    $lftName,
                ));
            }

            $lft = $node->getLft(); /* @phpstan-ignore method.notFound (HasNode method; a template bound cannot name a trait) */

            if ($lft !== null && $lft < $leastValue) {
                $leastValue = $lft;
                $rootNodeId = $node->getParentId(); /* @phpstan-ignore method.notFound (HasNode method; a template bound cannot name a trait) */
            }
        }

        return $rootNodeId;
    }

    /**
     * Build a list of nodes that retain the order that they were pulled from
     * the database.
     *
     * @return static<int, TModel>
     */
    public function toFlatTree(Model|int|string|false|null $root = false): static
    {
        if ($this->isEmpty()) {
            return new static;
        }

        [$groupedNodes, $roots] = $this->groupNodesByParent();

        return new static($this->flattenTree(
            $groupedNodes,
            $roots,
            $this->getRootNodeId($root),
        ));
    }

    /**
     * Group nodes by parent while keeping roots separate from scalar keys.
     *
     * @return array{array<array-key, list<TModel>>, list<TModel>}
     */
    protected function groupNodesByParent(): array
    {
        $first = $this->first();

        if ($first === null) {
            return [[], []];
        }

        $groupedNodes = [];
        $roots = [];
        $parentIds = [];

        foreach ($this->items as $node) {
            if (! isset($node->getAttributes()[$node->getKeyName()])) {
                throw new LogicException(sprintf(
                    'Nested set tree building for [%s] requires the [%s] column in the projection.',
                    $node::class,
                    $node->getKeyName(),
                ));
            }

            $key = $node->getKey();

            // A repeated node would appear in the tree twice and could hide a cycle from the check below.
            if (array_key_exists($key, $parentIds)) {
                throw new LogicException(sprintf(
                    'Nested set tree building for [%s] found the key [%s] more than once.',
                    $node::class,
                    $key,
                ));
            }

            $parentIdName = $node->getParentIdName(); /* @phpstan-ignore method.notFound (HasNode method; a template bound cannot name a trait) */

            if (! array_key_exists($parentIdName, $node->getAttributes())) {
                throw new LogicException(sprintf(
                    'Nested set tree building for [%s] requires the [%s] column in the projection.',
                    $node::class,
                    $parentIdName,
                ));
            }

            $parentId = $node->getParentId(); /* @phpstan-ignore method.notFound (HasNode method; a template bound cannot name a trait) */
            $parentIds[$key] = $parentId;

            if ($parentId === null) {
                $roots[] = $node;
            } else {
                $groupedNodes[$parentId][] = $node;
            }
        }

        $this->ensureNoNodeIsItsOwnAncestor($parentIds, $first::class);

        return [$groupedNodes, $roots];
    }

    /**
     * Ensure that no node is among its own ancestors.
     *
     * Damaged parent IDs can form a loop. Flattening one never finishes, and
     * linking one leaves "children" relations that lead back to themselves.
     *
     * @param array<array-key, null|int|string> $parentIds
     * @param class-string $model
     */
    protected function ensureNoNodeIsItsOwnAncestor(array $parentIds, string $model): void
    {
        // Each key records the walk that first reached it, so every node is followed once.
        $reachedFrom = [];

        foreach ($parentIds as $start => $parentId) {
            $key = $start;

            while ($key !== null && ! isset($reachedFrom[$key]) && array_key_exists($key, $parentIds)) {
                $reachedFrom[$key] = $start;
                $key = $parentIds[$key];
            }

            if ($key !== null && ($reachedFrom[$key] ?? null) === $start) {
                throw new LogicException(sprintf(
                    'Nested set tree building for [%s] found the key [%s] among its own ancestors.',
                    $model,
                    $key,
                ));
            }
        }
    }

    /**
     * Flatten a tree without recursive stack growth.
     *
     * @param array<array-key, list<TModel>> $groupedNodes
     * @param list<TModel> $roots
     * @return list<TModel>
     */
    protected function flattenTree(array $groupedNodes, array $roots, int|string|null $parentId): array
    {
        $nodes = [];
        $stack = [];
        $children = $this->nodesForParent($groupedNodes, $roots, $parentId);

        for ($index = count($children) - 1; $index >= 0; --$index) {
            $stack[] = $children[$index];
        }

        while ($stack !== []) {
            $node = array_pop($stack);
            $nodes[] = $node;

            $children = $this->nodesForParent($groupedNodes, $roots, $node->getKey());

            for ($index = count($children) - 1; $index >= 0; --$index) {
                $stack[] = $children[$index];
            }
        }

        return $nodes;
    }

    /**
     * Get nodes for a parent ID.
     *
     * @param array<array-key, list<TModel>> $groupedNodes
     * @param list<TModel> $roots
     * @return list<TModel>
     */
    protected function nodesForParent(
        array $groupedNodes,
        array $roots,
        int|string|null $parentId,
    ): array {
        return $parentId === null
            ? $roots
            : ($groupedNodes[$parentId] ?? []);
    }
}
