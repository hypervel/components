<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Connectors;

use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\PendingConnection;

use function array_map;
use function array_slice;
use function end;

class JumpChain
{
    /**
     * @param array<int, PendingConnection> $bastions
     */
    public function __construct(
        protected array $bastions,
    ) {
    }

    /**
     * Determine if the jump chain is empty.
     */
    public function isEmpty(): bool
    {
        return $this->bastions === [];
    }

    /**
     * Get the last bastion in the chain.
     */
    public function last(): PendingConnection
    {
        $last = end($this->bastions);

        if (! $last instanceof PendingConnection) {
            throw new ConnectionException('A bastion connector requires at least one bastion.');
        }

        return clone $last;
    }

    /**
     * Get the preceding bastions in the chain.
     *
     * @return array<int, PendingConnection>
     */
    public function preceding(): array
    {
        return array_map(
            fn (PendingConnection $bastion): PendingConnection => clone $bastion,
            array_slice($this->bastions, 0, -1),
        );
    }
}
