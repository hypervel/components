<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Connectors;

use Closure;

class ConnectedSession
{
    /**
     * @param array<int, Closure> $disconnectCallbacks
     */
    public function __construct(
        protected mixed $session,
        protected array $disconnectCallbacks = [],
    ) {
    }

    /**
     * Get the connected SSH2 session resource.
     */
    public function session(): mixed
    {
        return $this->session;
    }

    /**
     * Get callbacks that clean up connector-owned resources on disconnect.
     *
     * @return array<int, Closure>
     */
    public function disconnectCallbacks(): array
    {
        return $this->disconnectCallbacks;
    }
}
