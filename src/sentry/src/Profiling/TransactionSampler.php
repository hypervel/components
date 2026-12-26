<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Profiling;

use ExcimerLog;
use ExcimerProfiler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Sentry\State\CoroutineRuntimeContextStorage;
use Sentry\Options;

use function array_diff_key;
use function hrtime;
use function spl_object_id;

/**
 * @internal
 */
class TransactionSampler
{
    // Match the PHP SDK transaction profiler so profiles remain comparable across runtimes.
    private const float SAMPLE_PERIOD = 0.0101;

    private const int MAX_STACK_DEPTH = 128;

    private ?ExcimerProfiler $profiler = null;

    /** @var array<int|string, array<int, ProfileSamples>> */
    private array $recordings = [];

    /** @var array<int, ProfileSamples> */
    private array $previous = [];

    /**
     * Create a sampler shared by the worker's transaction profiles.
     */
    public function __construct(private readonly CoroutineRuntimeContextStorage $storage)
    {
    }

    /**
     * Create a profile for the current Sentry context or its originating coroutine.
     */
    public function createProfiler(Options $options): TransactionProfiler
    {
        return new TransactionProfiler($options, $this, $this->contextKey() ?? Coroutine::id());
    }

    /**
     * Start the native profiler when the first transaction begins recording.
     */
    public function start(int|string $owner, ProfileSamples $samples): void
    {
        $this->recordings[$owner][spl_object_id($samples)] = $samples;

        if ($this->profiler === null) {
            $this->profiler = new ExcimerProfiler;
            $this->profiler->setEventType(EXCIMER_REAL);
            $this->profiler->setPeriod(self::SAMPLE_PERIOD);
            $this->profiler->setMaxDepth(self::MAX_STACK_DEPTH);
            $this->profiler->setFlushCallback($this->sample(...), 1);
            $this->profiler->start();
        }
    }

    /**
     * Release the native timer when its final transaction stops recording.
     */
    public function stop(int|string $owner, ProfileSamples $samples): void
    {
        $id = spl_object_id($samples);
        unset($this->recordings[$owner][$id], $this->previous[$id]);

        if (empty($this->recordings[$owner])) {
            unset($this->recordings[$owner]);
        }

        if ($this->recordings === []) {
            $this->profiler?->stop();
            $this->profiler = null;
        }
    }

    /**
     * Attribute the native stack to the transactions running on this tick.
     */
    private function sample(ExcimerLog $log): void
    {
        $now = hrtime(true) / 1e9;
        // A transaction started without a context still follows its coroutine if a context starts later.
        $current = $this->recordings[Coroutine::id()] ?? [];
        $context = $this->contextKey();
        if ($context !== null) {
            $current += $this->recordings[$context] ?? [];
        }

        foreach (array_diff_key($this->previous, $current) as $samples) {
            $samples->markIdle($now);
        }
        $this->previous = $current;

        $trace = null;
        foreach ($current as $samples) {
            if (! $samples->tooLong) {
                $entry = $log[0];
                // @phpstan-ignore method.nonObject (the profiler flushes after every sample, so the log has an entry), method.nonObject (the profiler flushes after every sample, so the log has an entry)
                $samples->record($now, $trace ??= $entry->getTrace(), $entry->getEventCount());
            }
        }
    }

    /**
     * Keep Sentry context IDs distinct from numeric coroutine IDs.
     */
    private function contextKey(): ?string
    {
        $context = $this->storage->get();

        return $context === null ? null : 'context:' . $context->getId();
    }
}
