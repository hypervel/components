<?php

declare(strict_types=1);

namespace Hypervel\Inertia\DevTools;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Inertia\DevTools\Data\IncomingEntry;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Facades\Log;
use Throwable;

use function is_array;
use function is_object;
use function is_resource;
use function json_encode;
use function microtime;

class EntryStore
{
    private const string UNSERIALIZABLE = '[UNSERIALIZABLE]';

    protected const int SUPPRESS_SECONDS = 30;

    /**
     * Deliberately static: a write failure suppresses recording for a short window. Each
     * long-lived worker keeps its own breaker, and process-per-request setups reset it.
     */
    protected static ?float $suppressedUntil = null;

    protected ?IncomingEntry $pending = null;

    /**
     * Record the entry to persist once the request has been handled.
     */
    public function record(IncomingEntry $entry): void
    {
        $this->pending = $entry;
    }

    /**
     * Get the pending entry.
     */
    public function current(): ?IncomingEntry
    {
        return $this->pending;
    }

    /**
     * Discard the pending entry.
     */
    public function reset(): void
    {
        $this->pending = null;
    }

    /**
     * Persist the pending entry and prune expired entries.
     */
    public function flush(EntriesRepository $repo): void
    {
        $entry = $this->pending;

        if ($entry === null) {
            return;
        }

        $this->pending = null;

        if (static::$suppressedUntil !== null && microtime(true) < static::$suppressedUntil) {
            return;
        }

        try {
            $repo->save($entry->id, $this->sanitizeForJsonEncoding($entry->toArray()));

            $limit = config()->integer('inertia.devtools.storage.limit', 100);

            if ($limit > 0) {
                $repo->enforceTabLimit($entry->tabUuid, $limit);
            }

            // Pruning shares the storage directory, so a storage failure here must trip the
            // same breaker rather than break the response.
            $repo->pruneIfDue();

            static::$suppressedUntil = null;
        } catch (Throwable $e) {
            // A canceled request is not a storage failure, so it must not suspend recording
            // for the rest of the worker.
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            $firstFailure = static::$suppressedUntil === null;

            static::$suppressedUntil = microtime(true) + self::SUPPRESS_SECONDS;

            if ($firstFailure) {
                try {
                    Log::warning('Inertia DevTools: failed to persist entry: ' . $e->getMessage());
                } catch (Throwable $exception) {
                    // The log often shares the failing storage, such as a full disk, and
                    // recording must still never break the response.
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }
                }
            }
        }
    }

    /**
     * Replace leaf values that cannot be stored as JSON with a marker.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function sanitizeForJsonEncoding(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[$key] = is_array($value)
                ? $this->sanitizeForJsonEncoding($value)
                : ($this->isJsonEncodable($value) ? $value : self::UNSERIALIZABLE);
        }

        return $result;
    }

    /**
     * Determine if the value can be stored as JSON.
     */
    private function isJsonEncodable(mixed $value): bool
    {
        if (is_object($value) || is_resource($value)) {
            return false;
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== false;
    }

    /**
     * Reset the circuit breaker so recording resumes immediately.
     *
     * The breaker is shared by every request in the worker, so a reset during a request
     * resumes writes for all of them while storage may still be failing.
     */
    #[TestsOnly]
    public static function resetCircuitBreaker(): void
    {
        static::$suppressedUntil = null;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::resetCircuitBreaker();
    }
}
