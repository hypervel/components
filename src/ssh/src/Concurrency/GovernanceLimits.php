<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Concurrency;

use InvalidArgumentException;

class GovernanceLimits
{
    public function __construct(
        public readonly ?int $perTarget = null,
        public readonly ?int $perGroup = null,
        public readonly ?int $rate = null,
        public readonly ?int $rateWindow = null,
        public readonly ?int $fanout = null,
    ) {
        foreach ([
            'per-target concurrency' => $perTarget,
            'per-group concurrency' => $perGroup,
            'per-group rate' => $rate,
            'fan-out concurrency' => $fanout,
        ] as $name => $value) {
            if ($value !== null && $value < 0) {
                throw new InvalidArgumentException("SSH governance {$name} must not be negative.");
            }
        }

        if ($rateWindow !== null && $rateWindow <= 0) {
            throw new InvalidArgumentException('SSH governance per-group rate windows must be positive.');
        }
    }

    /**
     * Merge this limit set over a fallback limit set.
     */
    public function withFallback(self $fallback): self
    {
        return new self(
            perTarget: $this->perTarget ?? $fallback->perTarget,
            perGroup: $this->perGroup ?? $fallback->perGroup,
            rate: $this->rate ?? $fallback->rate,
            rateWindow: $this->rateWindow ?? $fallback->rateWindow,
            fanout: $this->fanout ?? $fallback->fanout,
        );
    }
}
