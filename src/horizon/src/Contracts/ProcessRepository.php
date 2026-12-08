<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Contracts;

interface ProcessRepository
{
    /**
     * Get all of the orphan process IDs and the times they were observed.
     *
     * @return array<int|string, int|string>
     */
    public function allOrphans(string $master): array;

    /**
     * Record the given process IDs as orphaned.
     *
     * @param array<int, int|string> $processIds
     */
    public function orphaned(string $master, array $processIds): void;

    /**
     * Get the process IDs orphaned for at least the given number of seconds.
     *
     * @return list<int|string>
     */
    public function orphanedFor(string $master, int $seconds): array;

    /**
     * Remove the given process IDs from the orphan list.
     *
     * @param array<int, int|string> $processIds
     */
    public function forgetOrphans(string $master, array $processIds): void;
}
