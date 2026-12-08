<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Contracts;

use Hypervel\Support\Collection;
use Hypervel\Telescope\EntryResult;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Storage\EntryQueryOptions;

interface EntriesRepository
{
    /**
     * Return an entry with the given ID.
     */
    public function find(string $id): EntryResult;

    /**
     * Return all the entries of a given type.
     *
     * @return array<int, EntryResult>|Collection<int, EntryResult>
     */
    public function get(?string $type, EntryQueryOptions $options): array|Collection;

    /**
     * Store the given entries.
     *
     * @param Collection<array-key, IncomingEntry> $entries
     */
    public function store(Collection $entries): void;

    /**
     * Store the given entry updates and return the failed updates.
     *
     * @param Collection<array-key, EntryUpdate> $updates
     * @return null|Collection<int, EntryUpdate>
     */
    public function update(Collection $updates): ?Collection;

    /**
     * Load the monitored tags from storage.
     */
    public function loadMonitoredTags(): void;

    /**
     * Determine if any of the given tags are currently being monitored.
     *
     * @param array<array-key, string> $tags
     */
    public function isMonitoring(array $tags): bool;

    /**
     * Get the list of tags currently being monitored.
     *
     * @return array<int, string>
     */
    public function monitoring(): array;

    /**
     * Begin monitoring the given list of tags.
     *
     * @param array<array-key, string> $tags
     */
    public function monitor(array $tags): void;

    /**
     * Stop monitoring the given list of tags.
     *
     * @param array<array-key, string> $tags
     */
    public function stopMonitoring(array $tags): void;
}
