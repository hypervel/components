<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Storage;

use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Json;
use Hypervel\Support\Str;
use Hypervel\Telescope\Contracts\ClearableRepository;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\Contracts\PrunableRepository;
use Hypervel\Telescope\Contracts\TerminableRepository;
use Hypervel\Telescope\EntryResult;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\IncomingExceptionEntry;
use Hypervel\Telescope\Telescope;
use JsonException;
use Throwable;

use function array_chunk;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function ctype_xdigit;
use function is_array;
use function is_null;
use function strlen;

class DatabaseEntriesRepository implements EntriesRepository, ClearableRepository, PrunableRepository, TerminableRepository
{
    /**
     * The default number of entries inserted at once.
     */
    public const int DEFAULT_CHUNK_SIZE = 1000;

    /**
     * Context key for the per-request monitored tags cache.
     */
    protected const string MONITORED_TAGS_CONTEXT_KEY = '__telescope.monitored_tags';

    /**
     * The database connection name that should be used.
     */
    protected readonly string $connection;

    /**
     * The number of entries that will be inserted at once into the database.
     *
     * @var positive-int
     */
    protected int $chunkSize = self::DEFAULT_CHUNK_SIZE;

    /**
     * Create a new database repository.
     *
     * @param null|positive-int $chunkSize
     */
    public function __construct(string $connection, ?int $chunkSize = null)
    {
        $this->connection = ConnectionName::requireWritable($connection);

        if ($chunkSize) {
            $this->chunkSize = $chunkSize;
        }
    }

    /**
     * Find the entry with the given ID.
     */
    public function find(string $id): EntryResult
    {
        $query = EntryModel::on($this->connection);

        if (strlen($id) < 36 && ctype_xdigit($id)) {
            $query->whereLike('uuid', $id . '%')->orderByDesc('sequence');
        } elseif (Str::isUuid($id)) {
            $query->where('uuid', $id);
        } else {
            // PostgreSQL rejects comparing a uuid column with a malformed value.
            throw (new ModelNotFoundException)->setModel(EntryModel::class, [$id]);
        }

        $entry = $query->firstOrFail();

        $tags = $this->table('telescope_entries_tags')
            ->where('entry_uuid', $entry->uuid)
            ->pluck('tag')
            ->all();

        /** @var array<array-key, mixed> $content */
        $content = $entry->content;

        return new EntryResult(
            $entry->uuid,
            null,
            $entry->batch_id,
            $entry->type,
            $entry->family_hash,
            $content,
            $entry->created_at,
            $tags
        );
    }

    /**
     * Return all the entries of a given type.
     *
     * @return Collection<int, EntryResult>
     */
    public function get(?string $type, EntryQueryOptions $options): Collection
    {
        return EntryModel::on($this->connection)
            ->withTelescopeOptions($type, $options)
            ->take($options->limit)
            ->orderByDesc('sequence')
            ->get()->reject(function ($entry) {
                return ! is_array($entry->content);
            })->map(function ($entry) {
                /** @var array<array-key, mixed> $content */
                $content = $entry->content;

                return new EntryResult(
                    $entry->uuid,
                    $entry->sequence,
                    $entry->batch_id,
                    $entry->type,
                    $entry->family_hash,
                    $content,
                    $entry->created_at,
                    []
                );
            })->values();
    }

    /**
     * Count the occurrences of an exception.
     */
    protected function countExceptionOccurrences(IncomingEntry $exception): int
    {
        return $this->table('telescope_entries')
            ->useWritePdo()
            ->where('type', EntryType::EXCEPTION)
            ->where('family_hash', $exception->familyHash())
            ->count();
    }

    /**
     * Store the given array of entries.
     */
    public function store(Collection $entries): void
    {
        if ($entries->isEmpty()) {
            return;
        }

        $exceptions = [];
        $ordinary = [];

        foreach ($entries as $entry) {
            if ($entry->isException()) {
                $exceptions[] = $entry;
            } else {
                $ordinary[] = $entry;
            }
        }

        if ($exceptions !== []) {
            $this->storeExceptions(new Collection($exceptions));
        }

        if ($ordinary === []) {
            return;
        }

        $table = $this->table('telescope_entries');
        $tags = [];

        foreach (array_chunk($ordinary, $this->chunkSize) as $chunk) {
            $rows = [];

            foreach ($chunk as $entry) {
                $row = $entry->toArray();
                $row['content'] = $this->encodeContent($entry->content);
                $rows[] = $row;

                if ($entry->tags !== []) {
                    $tags[$entry->uuid] = $entry->tags;
                }
            }
            $table->insert($rows);
            unset($rows);
        }

        if ($tags !== []) {
            $this->storeTags(new Collection($tags));
        }
    }

    /**
     * Encode entry content for storage.
     *
     * @param array<array-key, mixed> $content
     */
    protected function encodeContent(array $content): string
    {
        try {
            return Json::encode($content, Telescope::CONTENT_JSON_FLAGS);
        } catch (JsonException $exception) {
            if ($exception->getCode() !== JSON_ERROR_DEPTH) {
                throw $exception;
            }
        }

        // A one-key wrapper has the same root depth as the field in the full content array.
        foreach ($content as $key => $value) {
            try {
                Json::encode([$key => $value], Telescope::CONTENT_JSON_FLAGS);
            } catch (JsonException $exception) {
                if ($exception->getCode() !== JSON_ERROR_DEPTH) {
                    throw $exception;
                }

                $content[$key] = Telescope::PURGED_VALUE;
            }
        }

        return Json::encode($content, Telescope::CONTENT_JSON_FLAGS);
    }

    /**
     * Store the given array of exception entries.
     *
     * @param Collection<array-key, IncomingExceptionEntry> $exceptions
     */
    protected function storeExceptions(Collection $exceptions): void
    {
        $exceptions->chunk($this->chunkSize)->each(function ($chunked) {
            $occurrences = [];
            $lastUuids = [];

            $families = $chunked->groupBy(fn ($exception) => $exception->familyHash())
                ->sortKeys();

            $families
                ->each(function ($family, $familyHash) use (&$occurrences, &$lastUuids): void {
                    // @phpstan-ignore argument.type (a group has at least one entry)
                    $occurrences[$familyHash] = $this->countExceptionOccurrences($family->first());
                    // @phpstan-ignore property.nonObject (a group has at least one entry)
                    $lastUuids[$familyHash] = $family->last()->uuid;
                });

            $rows = $chunked->map(function ($exception) use (&$occurrences, $lastUuids) {
                $familyHash = $exception->familyHash();
                ++$occurrences[$familyHash];

                return array_merge($exception->toArray(), [
                    'family_hash' => $familyHash,
                    'should_display_on_index' => $exception->uuid === $lastUuids[$familyHash],
                    'content' => $this->encodeContent(
                        array_merge($exception->content, ['occurrences' => $occurrences[$familyHash]])
                    ),
                ]);
            })->all();

            $connection = DB::connection($this->connection);

            $connection->transaction(function () use ($connection, $families, $rows): void {
                $families->each(function ($family, $familyHash) use ($connection): void {
                    $connection->table('telescope_entries')
                        ->where('type', EntryType::EXCEPTION)
                        ->where('family_hash', $familyHash)
                        ->where('should_display_on_index', true)
                        ->update(['should_display_on_index' => false]);
                });

                $connection->table('telescope_entries')->insert($rows);
            });
        });

        $this->storeTags($exceptions->pluck('tags', 'uuid'));
    }

    /**
     * Store the tags for the given entries.
     *
     * @param Collection<string, array<array-key, string>> $results
     */
    protected function storeTags(Collection $results): void
    {
        $toInsert = [];

        foreach ($results as $uuid => $tags) {
            // PostgreSQL cannot update the same row twice in one upsert.
            foreach (array_unique($tags) as $tag) {
                $toInsert[] = [
                    'entry_uuid' => $uuid,
                    'tag' => $tag,
                ];

                if (count($toInsert) >= $this->chunkSize) {
                    $this->insertChunkOfTags($toInsert);
                    $toInsert = [];
                }
            }
        }

        if ($toInsert !== []) {
            $this->insertChunkOfTags($toInsert);
        }
    }

    /**
     * Store a chunk of tags even when some already exist.
     *
     * @param array<int, array{entry_uuid: string, tag: string}> $tags
     */
    protected function insertChunkOfTags(array $tags): void
    {
        $this->table('telescope_entries_tags')->upsert($tags, ['entry_uuid', 'tag'], ['entry_uuid']);
    }

    /**
     * Store the given entry updates and return the failed updates.
     *
     * @return Collection<int, EntryUpdate>
     */
    public function update(Collection $updates): Collection
    {
        $failedUpdates = [];

        foreach ($updates as $update) {
            $entry = $this->table('telescope_entries')
                ->useWritePdo()
                ->where('uuid', $update->uuid)
                ->where('type', $update->type)
                ->first();

            if (! $entry) {
                $failedUpdates[] = $update;

                continue;
            }

            $content = $this->encodeContent(
                array_merge(Json::decode($entry->content), $update->changes)
            );

            $this->table('telescope_entries')
                ->where('uuid', $update->uuid)
                ->where('type', $update->type)
                ->update(['content' => $content]);

            $this->updateTags($update);
        }

        return Collection::make($failedUpdates);
    }

    /**
     * Update tags of the given entry.
     */
    protected function updateTags(EntryUpdate $entry): void
    {
        if (! empty($entry->tagsChanges['added'])) {
            $this->storeTags(Collection::make([$entry->uuid => $entry->tagsChanges['added']]));
        }

        foreach (array_chunk($entry->tagsChanges['removed'], $this->chunkSize) as $tags) {
            $this->table('telescope_entries_tags')
                ->where('entry_uuid', $entry->uuid)
                ->whereIn('tag', $tags)
                ->delete();
        }
    }

    /**
     * Get the tags that should be monitored.
     *
     * @return null|array<int, string>
     */
    public function getMonitorTags(): ?array
    {
        return CoroutineContext::get(self::MONITORED_TAGS_CONTEXT_KEY, null);
    }

    /**
     * Set the tags that should be monitored.
     *
     * @param null|array<int, string> $tags
     */
    public function setMonitorTags(?array $tags): void
    {
        CoroutineContext::set(self::MONITORED_TAGS_CONTEXT_KEY, $tags);
    }

    /**
     * Load the monitored tags from storage.
     */
    public function loadMonitoredTags(): void
    {
        try {
            $this->setMonitorTags($this->monitoring());
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->setMonitorTags([]);
        }
    }

    /**
     * Determine if any of the given tags are currently being monitored.
     */
    public function isMonitoring(array $tags): bool
    {
        if (is_null($this->getMonitorTags())) {
            $this->loadMonitoredTags();
        }

        // @phpstan-ignore argument.type (the tags were just loaded)
        return count(array_intersect($tags, $this->getMonitorTags())) > 0;
    }

    /**
     * Get the list of tags currently being monitored.
     */
    public function monitoring(): array
    {
        return $this->table('telescope_monitoring')->pluck('tag')->all();
    }

    /**
     * Begin monitoring the given list of tags.
     */
    public function monitor(array $tags): void
    {
        $tags = array_values(array_unique($tags));

        if (empty($tags)) {
            return;
        }

        // Upsert so concurrent requests monitoring the same tag cannot collide on its primary key.
        $this->table('telescope_monitoring')->upsert(
            array_map(static fn (string $tag): array => ['tag' => $tag], $tags),
            ['tag'],
            ['tag'],
        );
    }

    /**
     * Stop monitoring the given list of tags.
     */
    public function stopMonitoring(array $tags): void
    {
        $this->table('telescope_monitoring')
            ->whereIn('tag', $tags)
            ->delete();
    }

    /**
     * Prune all of the entries older than the given date.
     */
    public function prune(DateTimeInterface $before, bool $keepExceptions): int
    {
        $query = $this->table('telescope_entries')
            ->where('created_at', '<', $before)
            ->orderBy('sequence');

        if ($keepExceptions) {
            $query->where('type', '!=', 'exception');
        }

        $totalDeleted = 0;

        do {
            $deleted = $query->take($this->chunkSize)->delete();

            $totalDeleted += $deleted;
        } while ($deleted !== 0);

        return $totalDeleted;
    }

    /**
     * Clear all the entries.
     */
    public function clear(): void
    {
        do {
            $deleted = $this->table('telescope_entries')->orderBy('sequence')->take($this->chunkSize)->delete();
        } while ($deleted !== 0);

        do {
            $deleted = $this->table('telescope_monitoring')->identifiedBy('tag')->orderBy('tag')->take($this->chunkSize)->delete();
        } while ($deleted !== 0);
    }

    /**
     * Perform any clean-up tasks needed after storing Telescope entries.
     */
    public function terminate(): void
    {
        $this->setMonitorTags(null);
    }

    /**
     * Get a query builder instance for the given table.
     */
    protected function table(string $table): Builder
    {
        return DB::connection($this->connection)->table($table);
    }
}
