<?php

declare(strict_types=1);

namespace Hypervel\RateLimiter;

use Closure;
use Hypervel\RateLimiter\Exceptions\InvalidRateLimitException;

use function hash;
use function hexdec;
use function is_array;
use function serialize;
use function sprintf;
use function substr;

class KeyResolver
{
    /**
     * The options every key is hashed with.
     *
     * @var array{seed: int}
     */
    protected array $hashOptions;

    /**
     * The serialized identity every key of this resolver starts with.
     */
    protected string $identityPrefix;

    /**
     * Create a new physical key resolver.
     *
     * @param null|(Closure(string): (null|list<string>|string)) $scopeResolver
     */
    public function __construct(
        protected string $prefix,
        protected ?Closure $scopeResolver = null,
    ) {
        if ($prefix === '') {
            throw new InvalidRateLimitException('The rate limiter prefix may not be empty.');
        }

        $this->hashOptions = ['seed' => (int) hexdec(substr(
            hash('xxh128', 'rate-limiter|' . $prefix),
            0,
            15,
        ))];
        $this->identityPrefix = serialize(['hypervel-rate-limiter-v1', $prefix]);
    }

    /**
     * Resolve a stable fixed-length physical key.
     */
    public function resolve(AdmissionPolicy|Backoff|Cooldown $policy, ?string $limiterName = null): string
    {
        $scopes = [];

        if ($limiterName !== null && ! ($policy instanceof AdmissionPolicy && $policy->global)) {
            $scopes = $this->scopeResolver?->__invoke($limiterName) ?? [];

            if (! is_array($scopes)) {
                $scopes = [$scopes];
            }
        }

        // Laravel's fallbackKey() changes only colliding named keys. Hypervel
        // always includes stable policy parameters so configuration changes
        // start independent state on every store.
        $identity = match (true) {
            $policy instanceof Limit => ['fixed-window', $policy->maxAttempts, $policy->decaySeconds, $policy->global],
            $policy instanceof CalendarWindow => ['calendar-window', $policy->maxAttempts, $policy->period, $policy->at, $policy->timezone, $policy->global],
            $policy instanceof SlidingWindow => ['sliding-window', $policy->maxAttempts, $policy->windowSeconds, $policy->global],
            $policy instanceof LeakyBucket => ['leaky-bucket', $policy->rate, $policy->periodMicroseconds, $policy->burst, $policy->global],
            $policy instanceof Backoff => ['exponential-backoff', $policy->after, $policy->initialDelay, $policy->maxDelay, $policy->resetAfter],
            $policy instanceof Cooldown => ['cooldown'],
            default => throw new InvalidRateLimitException(sprintf(
                'Policy [%s] is not supported.',
                $policy::class,
            )),
        };

        // serialize() prefixes every value with its type and length, so no value can imitate another part of the identity.
        return hash(
            'xxh128',
            $this->identityPrefix . serialize([$limiterName, $scopes, $policy->key, $identity]),
            false,
            $this->hashOptions,
        );
    }
}
