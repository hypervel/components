<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Ssh\Concurrency\GovernanceLimits;

final readonly class ScopedSession implements NonCopyableContext
{
    public function __construct(
        public Session $session,
        public OperationContext $context,
        public GovernanceLimits $limits,
        public ?GovernanceLimits $explicitLimits,
        public ?string $explicitOperationId,
        public ?float $connectTimeout,
        public ?float $authTimeout,
    ) {
    }

    /**
     * Carry explicit settings from a nested callback to any further checkouts it opens.
     */
    public function withOverrides(?GovernanceLimits $limits, ?string $operationId, ?float $connectTimeout, ?float $authTimeout): self
    {
        if ($limits !== null && $this->explicitLimits !== null && $limits !== $this->explicitLimits) {
            $limits = $limits->withFallback($this->explicitLimits);
        }

        $limits ??= $this->explicitLimits;
        $operationId ??= $this->explicitOperationId;
        $connectTimeout ??= $this->connectTimeout;
        $authTimeout ??= $this->authTimeout;

        if ($limits == $this->explicitLimits && $operationId === $this->explicitOperationId
            && $connectTimeout === $this->connectTimeout && $authTimeout === $this->authTimeout) {
            return $this;
        }

        return new self($this->session, $this->context, $this->limits, $limits, $operationId, $connectTimeout, $authTimeout);
    }

    /**
     * Pin this session and its settings for the duration of the callback.
     */
    public function run(string $key, ?self $previous, callable $callback): mixed
    {
        if ($this === $previous) {
            return $callback($this->session);
        }

        CoroutineContext::set($key, $this);
        try {
            return $callback($this->session);
        } finally {
            if ($previous === null) {
                CoroutineContext::forget($key);
            } else {
                CoroutineContext::set($key, $previous);
            }
        }
    }
}
