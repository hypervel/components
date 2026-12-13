<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Client;

use Closure;
use Hypervel\Grpc\Status;
use LogicException;

use function in_array;

/**
 * @internal
 */
final class AttemptReplay
{
    private int $configuredAttempts = 1;

    private bool $transparentRetryUsed = false;

    /**
     * Create a replay controller for one logical gRPC call.
     *
     * @param Closure(int, StreamState): void $attemptFactory
     */
    public function __construct(
        private ?Closure $attemptFactory,
        private readonly ?RetryPolicy $policy = null,
    ) {
    }

    /**
     * Determine whether an initial attempt still needs replay state.
     */
    public static function canReplayInitialState(StreamState $state, ?RetryPolicy $policy): bool
    {
        return self::canReplayState($state, $policy, 1, false);
    }

    /**
     * Attach replay release tracking to the active attempt state.
     */
    public function bind(StreamState $state): void
    {
        if ($this->attemptFactory === null) {
            return;
        }

        if (! $this->hasRemainingAttempts()) {
            $this->release();

            return;
        }

        if (! $this->releaseIfNotReplayable($state)) {
            $state->bindReplay($this);
        }
    }

    /**
     * Release replay state when the observed attempt can no longer be replayed.
     */
    public function releaseIfNotReplayable(StreamState $state): bool
    {
        if ($this->attemptFactory === null) {
            return true;
        }

        if (! self::canReplayState($state, $this->policy, $this->configuredAttempts, $this->transparentRetryUsed)) {
            $this->release();

            return true;
        }

        return $state->isComplete();
    }

    /**
     * Release the retained attempt factory and captured request body.
     */
    public function release(): void
    {
        $this->attemptFactory = null;
    }

    /**
     * Determine whether the attempt qualifies for a transparent retry.
     */
    public function canTransparentRetry(StreamState $state): bool
    {
        return ! $this->transparentRetryUsed
            && ! $state->committed()
            && $state->refusedBeforeHeaders();
    }

    /**
     * Resolve policy retry eligibility and any parsed pushback delay in seconds.
     */
    public function configuredRetryPushback(StreamState $state, Status $status): float|false|null
    {
        return self::matchPolicyPushback($state, $status, $this->policy, $this->configuredAttempts);
    }

    /**
     * Determine whether the attempt qualifies for any retry.
     */
    public function canRetry(StreamState $state, Status $status): bool
    {
        return $this->canTransparentRetry($state)
            || $this->configuredRetryPushback($state, $status) !== false;
    }

    /**
     * Start the next transport attempt without mutating published counters.
     */
    public function startNextAttempt(StreamState $state, bool $transparent): void
    {
        $attemptFactory = $this->attemptFactory ?? throw new LogicException(
            'The retryable gRPC call has no attempt factory.',
        );

        $previousAttempts = $transparent
            ? $this->configuredAttempts - 1
            : $this->configuredAttempts;

        $attemptFactory($previousAttempts, $state);
    }

    /**
     * Record a published retry attempt and bind release tracking to its state.
     */
    public function recordPublishedAttempt(StreamState $state, bool $transparent): void
    {
        if ($transparent) {
            $this->transparentRetryUsed = true;
        } else {
            ++$this->configuredAttempts;
        }

        $this->bind($state);
    }

    /**
     * Return the total number of published transport attempts.
     */
    public function totalAttempts(): int
    {
        return $this->configuredAttempts + ($this->transparentRetryUsed ? 1 : 0);
    }

    /**
     * Determine whether any transparent or configured retry budget remains.
     */
    private function hasRemainingAttempts(): bool
    {
        return ! $this->transparentRetryUsed
            || ($this->policy !== null && $this->configuredAttempts < $this->policy->maxAttempts);
    }

    /**
     * Determine whether an observed state can still be replayed.
     */
    private static function canReplayState(
        StreamState $state,
        ?RetryPolicy $policy,
        int $configuredAttempts,
        bool $transparentRetryUsed,
    ): bool {
        if ($state->committed() || $state->isAbandoned()) {
            return false;
        }

        if (! $state->isComplete()) {
            return true;
        }

        $status = $state->finalStatus();

        if ($status === null) {
            return false;
        }

        return (! $transparentRetryUsed && $state->refusedBeforeHeaders())
            || self::matchPolicyPushback($state, $status, $policy, $configuredAttempts) !== false;
    }

    /**
     * Determine whether a settled state satisfies the retry policy and parse any pushback delay.
     */
    private static function matchPolicyPushback(
        StreamState $state,
        Status $status,
        ?RetryPolicy $policy,
        int $configuredAttempts,
    ): float|false|null {
        if (
            $policy === null
            || $configuredAttempts >= $policy->maxAttempts
            || $state->committed()
            || ! $state->trailersOnly()
            || ! in_array($status->code(), $policy->retryableStatusCodes, true)
        ) {
            return false;
        }

        if (! $state->hasRetryPushback()) {
            return null;
        }

        $pushback = $state->retryPushback();

        return $pushback === null
            ? false
            : (RetryBackoff::parsePushbackDelay($pushback) ?? false);
    }
}
