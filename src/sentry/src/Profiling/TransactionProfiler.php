<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Profiling;

use Sentry\Options;
use Sentry\Profiling\Profile;
use Sentry\Profiling\ProfilerInterface;

use function hrtime;
use function microtime;

/**
 * @internal
 */
class TransactionProfiler implements ProfilerInterface
{
    private readonly Profile $profile;

    private ?ProfileSamples $samples;

    /**
     * Create a profiler for a single sampled transaction.
     */
    public function __construct(
        Options $options,
        private readonly TransactionSampler $sampler,
        private readonly int|string $owner,
    ) {
        $this->profile = new Profile($options);
        $this->profile->setStartTimeStamp(microtime(true));
        $this->samples = new ProfileSamples(hrtime(true) / 1e9);
    }

    /**
     * Release an unfinished transaction's recording.
     */
    public function __destruct()
    {
        if ($this->samples !== null) {
            $this->sampler->stop($this->owner, $this->samples);
        }
    }

    /**
     * Start collecting stack samples.
     */
    public function start(): void
    {
        if ($this->samples !== null) {
            $this->sampler->start($this->owner, $this->samples);
        }
    }

    /**
     * Stop collecting samples and attach them to the SDK profile.
     */
    public function stop(): void
    {
        if ($this->samples !== null) {
            $this->sampler->stop($this->owner, $this->samples);
            $this->profile->setExcimerLog($this->samples->finish());
            $this->samples = null;
        }
    }

    /**
     * Get the transaction profile.
     */
    public function getProfile(): Profile
    {
        return $this->profile;
    }
}
