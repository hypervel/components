<?php

declare(strict_types=1);

namespace Hypervel\Log;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\ReplicableContext;
use Hypervel\Log\Handlers\FingersCrossedHandler;
use Hypervel\Log\Handlers\FingersCrossedState;
use Hypervel\Log\Processors\UidProcessor;
use WeakMap;

/**
 * @internal
 */
final class LogState implements ReplicableContext
{
    private const string CONTEXT_KEY = '__log.state';

    /** @var array<array-key, mixed> */
    public array $shared = [];

    /** @var null|WeakMap<object, LoggerState> */
    public ?WeakMap $channels = null;

    /** @var null|WeakMap<FingersCrossedHandler, FingersCrossedState> */
    public ?WeakMap $buffers = null;

    /** @var null|WeakMap<UidProcessor, string> */
    public ?WeakMap $identifiers = null;

    /**
     * Get the current log state, creating it on first use.
     */
    public static function current(): self
    {
        return self::existing() ?? CoroutineContext::set(self::CONTEXT_KEY, new self);
    }

    /**
     * Get the log state without creating it.
     */
    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }

    /**
     * Copy the request context and identifiers, leaving buffered records and logging depth behind.
     */
    public function replicate(): static
    {
        $copy = new self;
        $copy->shared = $this->shared;

        if ($this->channels !== null) {
            $copy->channels = new WeakMap;

            foreach ($this->channels as $family => $state) {
                $copy->channels[$family] = $state->replicate();
            }
        }

        if ($this->identifiers !== null) {
            $copy->identifiers = clone $this->identifiers;
        }

        return $copy;
    }
}
