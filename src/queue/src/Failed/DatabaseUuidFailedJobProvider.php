<?php

declare(strict_types=1);

namespace Hypervel\Queue\Failed;

use DateTimeInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Str;
use Throwable;

use function is_array;
use function is_null;
use function is_string;
use function json_decode;
use function mb_convert_encoding;

class DatabaseUuidFailedJobProvider implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    /**
     * Create a new database failed job provider.
     */
    public function __construct(
        protected ConnectionResolverInterface $resolver,
        protected ?string $database,
        protected string $table,
    ) {
        ConnectionName::requireWritable($database);
    }

    /**
     * Log a failed job into storage.
     */
    public function log(string $connection, string $queue, string $payload, Throwable $exception): int|string|null
    {
        $decoded = json_decode($payload, true);
        $uuid = is_array($decoded)
            && isset($decoded['uuid'])
            && is_string($decoded['uuid'])
            && $decoded['uuid'] !== ''
                ? $decoded['uuid']
                : (string) Str::uuid();

        $this->getTable()->insert([
            'uuid' => $uuid,
            'connection' => $connection,
            'queue' => $queue,
            'payload' => $payload,
            'exception' => (string) mb_convert_encoding((string) $exception, 'UTF-8'),
            'failed_at' => Date::now(),
        ]);

        return $uuid;
    }

    /**
     * Get the IDs of all of the failed jobs.
     *
     * @return list<int|string>
     */
    public function ids(?string $queue = null): array
    {
        // @phpstan-ignore return.type (default queries and keyless plucks return sequential rows and mapping preserves the keys)
        return $this->getTable()->useWritePdo()
            ->when(! is_null($queue), fn ($query) => $query->where('queue', $queue))
            ->orderBy('id', 'desc')
            ->pluck('uuid')
            ->all();
    }

    /**
     * Get a list of all of the failed jobs.
     *
     * @return list<object>
     */
    public function all(): array
    {
        // @phpstan-ignore return.type (default queries and keyless plucks return sequential rows and mapping preserves the keys)
        return $this->getTable()->orderBy('id', 'desc')->get()->map(function ($record) {
            $record->id = $record->uuid;
            unset($record->uuid);

            return $record;
        })->all();
    }

    /**
     * Get a single failed job.
     */
    public function find(mixed $id): ?object
    {
        if ($record = $this->getTable()->useWritePdo()->where('uuid', $id)->first()) {
            $record->id = $record->uuid;
            unset($record->uuid);
        }

        return $record;
    }

    /**
     * Delete a single failed job from storage.
     */
    public function forget(mixed $id): bool
    {
        return $this->getTable()->where('uuid', $id)->delete() > 0;
    }

    /**
     * Flush the failed jobs from storage.
     */
    public function flush(?int $hours = null, ?string $queue = null): void
    {
        $this->getTable()->when($hours, function ($query, $hours) {
            $query->where('failed_at', '<=', Date::now()->subHours($hours));
        })->when(! is_null($queue), function ($query) use ($queue) {
            $query->where('queue', $queue);
        })->delete();
    }

    /**
     * Prune all of the entries older than the given date.
     */
    public function prune(DateTimeInterface $before): int
    {
        $query = $this->getTable()->where('failed_at', '<', $before);

        $totalDeleted = 0;

        do {
            $deleted = $query->take(1000)->delete();

            $totalDeleted += $deleted;
        } while ($deleted !== 0);

        return $totalDeleted;
    }

    /**
     * Count the failed jobs.
     */
    public function count(?string $connection = null, ?string $queue = null): int
    {
        return $this->getTable()
            ->when($connection !== null, fn ($builder) => $builder->where('connection', $connection))
            ->when($queue !== null, fn ($builder) => $builder->where('queue', $queue))
            ->count();
    }

    /**
     * Get a new query builder instance for the table.
     */
    public function getTable(): Builder
    {
        return $this->resolver->connection(
            $this->database ?? ConnectionName::requireWritable($this->resolver->getDefaultConnection())
        )->table($this->table);
    }
}
