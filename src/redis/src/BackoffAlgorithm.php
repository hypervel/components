<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Redis;

enum BackoffAlgorithm: string
{
    case Default = 'default';
    case DecorrelatedJitter = 'decorrelated_jitter';
    case FullJitter = 'full_jitter';
    case EqualJitter = 'equal_jitter';
    case Exponential = 'exponential';
    case Uniform = 'uniform';
    case Constant = 'constant';

    /** @internal */
    public function nativeValue(): int
    {
        return match ($this) {
            self::Default => Redis::BACKOFF_ALGORITHM_DEFAULT,
            self::DecorrelatedJitter => Redis::BACKOFF_ALGORITHM_DECORRELATED_JITTER,
            self::FullJitter => Redis::BACKOFF_ALGORITHM_FULL_JITTER,
            self::EqualJitter => Redis::BACKOFF_ALGORITHM_EQUAL_JITTER,
            self::Exponential => Redis::BACKOFF_ALGORITHM_EXPONENTIAL,
            self::Uniform => Redis::BACKOFF_ALGORITHM_UNIFORM,
            self::Constant => Redis::BACKOFF_ALGORITHM_CONSTANT,
        };
    }
}
