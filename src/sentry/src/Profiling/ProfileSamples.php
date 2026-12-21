<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Profiling;

use function array_key_last;
use function array_slice;
use function serialize;

/**
 * @internal
 *
 * @phpstan-type Frame array{file: string, line: int, class?: string, function?: string, closure_line?: int, ...}
 * @phpstan-type Sample array{trace: array<int, Frame>, timestamp: float, event_count?: int}
 */
class ProfileSamples
{
    // Sentry's Profile discards a recording whose last converted sample falls after 30 seconds.
    private const float MAX_DURATION = 30.0;

    /** @var list<Sample> */
    private array $samples = [];

    /** @var array<string, Frame> */
    private array $frames = [];

    private ?float $idleSince = null;

    public private(set) bool $tooLong = false;

    /**
     * Capture the monotonic origin used for this transaction's sample timestamps.
     */
    public function __construct(private readonly float $startedAt)
    {
    }

    /**
     * Remember the first tick spent outside the transaction between two samples.
     */
    public function markIdle(float $now): void
    {
        if ($this->samples !== []) {
            $this->idleSince ??= $now - $this->startedAt;
        }
    }

    /**
     * Record a stack captured while this transaction was running.
     *
     * @param array<int, Frame> $trace
     */
    public function record(float $now, array $trace, int $eventCount): void
    {
        if ($this->idleSince !== null) {
            $this->samples[] = ['trace' => [], 'timestamp' => $this->idleSince];
            $this->idleSince = null;
        }

        // Flushing one native sample at a time loses Excimer's frame sharing across samples.
        foreach ($trace as $index => $frame) {
            $trace[$index] = $this->frames[serialize($frame)] ??= $frame;
        }

        $previous = array_key_last($this->samples);
        $this->samples[] = [
            'trace' => $trace,
            'timestamp' => $now - $this->startedAt,
            'event_count' => $eventCount,
        ];

        // The SDK can backdate a coalesced sample, but no earlier than its predecessor.
        // Keep both so the SDK still records the original reason for dropping the profile.
        if ($previous !== null && $this->samples[$previous]['timestamp'] > self::MAX_DURATION) {
            $this->samples = array_slice($this->samples, -2);
            $this->frames = [];
            $this->tooLong = true;
        }
    }

    /**
     * Return the samples for the SDK and release the frame lookup.
     *
     * @return list<Sample>
     */
    public function finish(): array
    {
        $this->frames = [];

        return $this->samples;
    }
}
