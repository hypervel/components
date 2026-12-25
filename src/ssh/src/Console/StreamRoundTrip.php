<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console;

use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Support\Sleep;
use InvalidArgumentException;

use function feof;
use function fread;
use function fwrite;
use function hash_final;
use function hash_init;
use function hash_update;
use function hrtime;
use function min;
use function stream_set_blocking;
use function strlen;
use function substr;

class StreamRoundTrip
{
    protected const int MIN_BACKOFF_US = 200;

    protected const int MAX_BACKOFF_US = 20_000;

    /**
     * Send and verify a workload while allowing both stream directions to progress.
     *
     * @param resource $stream
     */
    public static function run(mixed $stream, WorkloadPayload $payload, int $inactivityTimeout): int
    {
        if ($inactivityTimeout <= 0) {
            throw new InvalidArgumentException('SSH workload stream inactivity timeouts must be positive.');
        }

        if (! stream_set_blocking($stream, false)) {
            throw new SshException('Unable to make the SSH workload stream nonblocking.');
        }

        $chunks = $payload->chunks();
        $chunks->rewind();
        $pending = $chunks->current();
        $pendingOffset = 0;
        $sent = 0;
        $received = 0;
        $hash = hash_init('sha256');
        $timeoutNanoseconds = $inactivityTimeout * 1_000_000_000;
        $deadline = hrtime(true) + $timeoutNanoseconds;
        $backoffUs = self::MIN_BACKOFF_US;

        while ($sent < $payload->size() || $received < $payload->size()) {
            $progressed = false;

            if ($sent < $payload->size()) {
                $written = fwrite($stream, substr($pending, $pendingOffset));

                if ($written === false) {
                    throw new SshException('Unable to write the SSH workload stream.');
                }

                if ($written > 0) {
                    $sent += $written;
                    $pendingOffset += $written;
                    $progressed = true;

                    if ($pendingOffset === strlen($pending)) {
                        $chunks->next();
                        $pending = $chunks->valid() ? $chunks->current() : '';
                        $pendingOffset = 0;
                    }
                }
            }

            $remaining = $payload->size() - $received;

            if ($remaining > 0) {
                $chunk = fread($stream, min(WorkloadPayload::CHUNK_SIZE, $remaining));

                if ($chunk === false) {
                    throw new SshException('Unable to read the SSH workload stream.');
                }

                if ($chunk === '') {
                    if (feof($stream)) {
                        throw new SshException('The SSH workload stream closed before returning the complete payload.');
                    }
                } else {
                    $received += strlen($chunk);
                    hash_update($hash, $chunk);
                    $progressed = true;
                }
            }

            if ($progressed) {
                $deadline = hrtime(true) + $timeoutNanoseconds;
                $backoffUs = self::MIN_BACKOFF_US;

                continue;
            }

            if (hrtime(true) >= $deadline) {
                throw new TimeoutException("The SSH workload stream made no progress for {$inactivityTimeout} seconds.");
            }

            Sleep::usleep($backoffUs);
            $backoffUs = min($backoffUs * 2, self::MAX_BACKOFF_US);
        }

        if (hash_final($hash) !== $payload->sha256()) {
            throw new SshException('The SSH workload stream response did not match the sent payload.');
        }

        return $received;
    }
}
