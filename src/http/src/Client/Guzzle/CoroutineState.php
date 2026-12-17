<?php

declare(strict_types=1);

namespace Hypervel\Http\Client\Guzzle;

use ArrayObject;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\TaskQueue;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Coroutine\Coroutine;
use Throwable;

use function spl_object_id;

/**
 * Keep transfers and their cancellation callbacks within their owning coroutine.
 */
class CoroutineState implements NonCopyableContext
{
    protected const string CONTEXT_KEY = '__http.guzzle_state';

    public readonly TaskQueue $queue;

    /** @var array<int, PromiseInterface> */
    protected array $promises = [];

    protected int $generation = 0;

    /**
     * Create a queue whose lifetime follows its coroutine rather than the process.
     */
    public function __construct()
    {
        $this->queue = new TaskQueue(false);
    }

    /**
     * Get the current coroutine's state without creating it.
     */
    public static function current(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }

    /**
     * Get or create the state for the current execution, including outside coroutines.
     */
    public static function forCurrent(): self
    {
        return static::current()
            ?? static::forCurrentCoroutine()
            ?? CoroutineContext::set(self::CONTEXT_KEY, new self);
    }

    /**
     * Get or create the current coroutine's state, or return null outside a coroutine.
     */
    public static function forCurrentCoroutine(): ?self
    {
        $context = CoroutineContext::getContainer(0);
        if (! $context instanceof ArrayObject) {
            return null;
        }

        $state = $context[self::CONTEXT_KEY] ?? null;
        if (! $state instanceof self) {
            $state = $context[self::CONTEXT_KEY] = new self;
            Coroutine::defer($state->finish(...));
        }

        return $state;
    }

    /**
     * Retain pending transport work in its owner's context until it settles.
     */
    public function track(PromiseInterface $promise): void
    {
        $identifier = spl_object_id($promise);
        if (isset($this->promises[$identifier]) || $promise->getState() !== PromiseInterface::PENDING) {
            return;
        }

        // A queued release can outlive its canceled promise and see a retry with the same object ID.
        $generation = $this->generation;
        $this->promises[$identifier] = $promise;
        $release = function () use ($identifier, $generation): void {
            if ($generation === $this->generation) {
                unset($this->promises[$identifier]);
            }
        };

        $promise->then($release, $release);
    }

    /**
     * Cancel unfinished transport work.
     */
    public function cancel(): void
    {
        $failure = null;

        while ($this->promises !== []) {
            $promises = $this->promises;
            $this->promises = [];
            ++$this->generation;

            foreach ($promises as $promise) {
                try {
                    $promise->cancel();
                } catch (Throwable $exception) {
                    $failure = Coroutine::preferCancellation($failure, $exception);
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Finish cancellation and queued callbacks before reporting cleanup failures.
     */
    public function finish(): void
    {
        $failure = null;

        do {
            try {
                $this->cancel();
                $this->queue->run();
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        } while ($this->promises !== [] || ! $this->queue->isEmpty());

        if ($failure !== null) {
            throw $failure;
        }
    }
}
