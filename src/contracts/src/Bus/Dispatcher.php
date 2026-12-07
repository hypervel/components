<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Bus;

use Hypervel\Foundation\Bus\PendingChain;
use Hypervel\Support\Attributes\BootOnly;

interface Dispatcher
{
    /**
     * Dispatch a command to its appropriate handler.
     */
    public function dispatch(mixed $command): mixed;

    /**
     * Dispatch a command to its appropriate handler in the current process.
     *
     * Queueable jobs will be dispatched to the "sync" queue.
     */
    public function dispatchSync(mixed $command, mixed $handler = null): mixed;

    /**
     * Dispatch a command to its appropriate handler in the current process.
     */
    public function dispatchNow(mixed $command, mixed $handler = null): mixed;

    /**
     * Dispatch a command to its appropriate handler after the current process.
     */
    public function dispatchAfterResponse(mixed $command, mixed $handler = null): void;

    /**
     * Create a new chain of queueable jobs.
     */
    public function chain(mixed $jobs = null): PendingChain;

    /**
     * Determine if the given command has a handler.
     */
    public function hasCommandHandler(mixed $command): bool;

    /**
     * Retrieve the handler for a command.
     */
    public function getCommandHandler(mixed $command): mixed;

    /**
     * Set the pipes commands should be piped through before dispatching.
     *
     * @param array<array-key, callable|object|string> $pipes
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function pipeThrough(array $pipes): static;

    /**
     * Map a command to a handler.
     *
     * @param array<class-string, string> $map
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function map(array $map): static;

    /**
     * Allow dispatching after responses.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withDispatchingAfterResponses(): static;

    /**
     * Disable dispatching after responses.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withoutDispatchingAfterResponses(): static;
}
