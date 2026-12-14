<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Pool\PoolManager;

use function count;
use function is_dir;
use function is_readable;
use function memory_get_peak_usage;
use function memory_get_usage;
use function preg_match;

final readonly class ResourceSnapshot
{
    /**
     * Create a process resource snapshot.
     */
    public function __construct(
        public int $heapBytes,
        public int $peakHeapBytes,
        public ?int $residentBytes,
        public ?int $openFileDescriptors,
        public int $coroutines,
        public int $sessionReservations,
    ) {
    }

    /**
     * Capture current process and SSH resource values.
     */
    public static function capture(PoolManager $poolManager): self
    {
        return new self(
            heapBytes: memory_get_usage(true),
            peakHeapBytes: memory_get_peak_usage(true),
            residentBytes: self::residentBytes(),
            openFileDescriptors: self::openFileDescriptors(),
            coroutines: (int) Coroutine::stats()['coroutine_num'],
            sessionReservations: $poolManager->getSessionReservationCount(),
        );
    }

    /**
     * Get the snapshot as serializable values.
     *
     * @return array<string, null|int>
     */
    public function toArray(): array
    {
        return [
            'heap_bytes' => $this->heapBytes,
            'peak_heap_bytes' => $this->peakHeapBytes,
            'resident_bytes' => $this->residentBytes,
            'open_file_descriptors' => $this->openFileDescriptors,
            'coroutines' => $this->coroutines,
            'session_reservations' => $this->sessionReservations,
        ];
    }

    /**
     * Read the resident-set size on Linux.
     */
    private static function residentBytes(): ?int
    {
        if (! is_readable('/proc/self/status')) {
            return null;
        }

        $status = file_get_contents('/proc/self/status');

        if ($status === false || preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * 1024;
    }

    /**
     * Count open file descriptors on Linux.
     */
    private static function openFileDescriptors(): ?int
    {
        if (! is_dir('/proc/self/fd')) {
            return null;
        }

        $entries = scandir('/proc/self/fd');

        return $entries === false ? null : count($entries) - 2;
    }
}
