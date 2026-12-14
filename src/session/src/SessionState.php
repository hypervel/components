<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Context\ReplicableContext;

/**
 * @internal session data that follows a store into a copied coroutine context
 */
final class SessionState implements ReplicableContext
{
    /**
     * Create the state for one session store.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function __construct(
        public bool $started = false,
        public ?string $id = null,
        public array $attributes = [],
    ) {
    }

    /**
     * Copy the attributes by value even when an array operation holds a reference.
     */
    public function replicate(): static
    {
        return new self($this->started, $this->id, $this->attributes);
    }
}
