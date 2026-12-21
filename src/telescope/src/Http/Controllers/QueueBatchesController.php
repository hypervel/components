<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Bus\BatchRepository;
use Hypervel\Support\Collection;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\Storage\EntryQueryOptions;
use Hypervel\Telescope\Watchers\BatchWatcher;

class QueueBatchesController extends EntryController
{
    /**
     * The entry type for the controller.
     */
    protected function entryType(): string
    {
        return EntryType::BATCH;
    }

    /**
     * The watcher class for the controller.
     */
    protected function watcher(): string
    {
        return BatchWatcher::class;
    }

    /**
     * Get an entry with the given ID.
     *
     * @return array<string, mixed>
     */
    public function show(EntriesRepository $storage, string $id): array
    {
        $batch = app(BatchRepository::class)->find($id)?->loadMissingJobCounts();

        $storage->update(Collection::make([
            new EntryUpdate(
                $id,
                EntryType::BATCH,
                $batch?->toArray() ?: []
            ),
        ]));

        $entry = $storage->find($id)->generateAvatar();

        return [
            'entry' => $entry,
            'batch' => $storage->get(null, EntryQueryOptions::forBatchId($entry->batchId)->limit(-1)),
        ];
    }
}
