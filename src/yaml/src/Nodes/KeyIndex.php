<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Nodes;

class KeyIndex
{
    /** @var array<string, int> */
    private array $scalars = [];

    /** @var array<int, Node> */
    private array $dynamic = [];

    /**
     * Find a key without retaining canonical forms of mutable values.
     */
    public function find(Node $key, KeyComparator $comparator): ?int
    {
        $key = $comparator->resolve($key);

        if ($key instanceof Scalar) {
            $identity = $comparator->scalarKey($key);

            if (isset($this->scalars[$identity])) {
                return $this->scalars[$identity];
            }
        }

        foreach ($this->dynamic as $index => $existing) {
            if ($comparator->equals($existing, $key)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Index a key or return the position of an existing equal key.
     */
    public function add(Node $key, int $index, KeyComparator $comparator): ?int
    {
        $key = $comparator->resolve($key);
        $identity = $key instanceof Scalar ? $comparator->scalarKey($key) : null;

        if ($identity !== null && isset($this->scalars[$identity])) {
            return $this->scalars[$identity];
        }

        foreach ($this->dynamic as $existingIndex => $existing) {
            if ($comparator->equals($existing, $key)) {
                return $existingIndex;
            }
        }

        if ($key instanceof Scalar && $comparator->isStable($key)) {
            $this->scalars[$identity] = $index;
        } else {
            $this->dynamic[$index] = $key;
        }

        return null;
    }

    /**
     * Remove the entry owned by a mapping without rescanning other keys.
     */
    public function forget(Node $key, int $index, KeyComparator $comparator): void
    {
        $key = $comparator->resolve($key);

        if ($key instanceof Scalar && $comparator->isStable($key)) {
            unset($this->scalars[$comparator->scalarKey($key)]);
        } else {
            unset($this->dynamic[$index]);
        }
    }
}
