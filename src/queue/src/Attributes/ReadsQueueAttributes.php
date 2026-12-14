<?php

declare(strict_types=1);

namespace Hypervel\Queue\Attributes;

use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Traits\ReadsClassAttributes;

trait ReadsQueueAttributes
{
    use ReadsClassAttributes;

    /**
     * Resolve the retry expiration time from a target's RetryFor attribute.
     */
    protected function retryForDeadline(object $target): ?CarbonImmutable
    {
        /** @var ?int $retryFor */
        $retryFor = $this->getAttributeValue($target, RetryFor::class);

        if ($retryFor === null) {
            return null;
        }

        $deadline = CarbonImmutable::now()->addSeconds($retryFor);

        return $retryFor > 0 ? $deadline->ceilSecond() : $deadline;
    }
}
