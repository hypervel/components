<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Cache\CacheManager;
use Hypervel\Http\Request;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\Storage\EntryQueryOptions;
use Hypervel\Telescope\Telescope;

abstract class EntryController
{
    public function __construct(protected readonly CacheManager $cache)
    {
    }

    /**
     * The entry type for the controller.
     */
    abstract protected function entryType(): string;

    /**
     * The watcher class for the controller.
     */
    abstract protected function watcher(): string;

    /**
     * List the entries of the given type.
     *
     * @return array<string, mixed>
     */
    public function index(Request $request, EntriesRepository $storage): array
    {
        return [
            'entries' => $storage->get(
                $this->entryType(),
                EntryQueryOptions::fromRequest($request)
            ),
            'status' => $this->status(),
        ];
    }

    /**
     * Get an entry with the given ID.
     *
     * @return array<string, mixed>
     */
    public function show(EntriesRepository $storage, string $id): array
    {
        $entry = $storage->find($id)->generateAvatar();

        return [
            'entry' => $entry,
            'batch' => $storage->get(null, EntryQueryOptions::forBatchId($entry->batchId)->limit(-1)),
        ];
    }

    /**
     * Determine the watcher recording status.
     */
    protected function status(): string
    {
        if (! config()->boolean('telescope.enabled')) {
            return 'disabled';
        }

        if (Telescope::isRecordingPaused($this->cache)) {
            return 'paused';
        }

        // @phpstan-ignore hypervel.untypedConfigRead (Watcher definitions accept a boolean or an array of options.)
        $watcher = config('telescope.watchers.' . $this->watcher());

        if (! $watcher || (isset($watcher['enabled']) && ! $watcher['enabled'])) {
            return 'off';
        }

        return 'enabled';
    }
}
