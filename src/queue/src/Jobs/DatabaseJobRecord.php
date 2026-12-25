<?php

declare(strict_types=1);

namespace Hypervel\Queue\Jobs;

use Hypervel\Support\CarbonImmutable;
use stdClass;

/**
 * @property int $id
 * @property string $payload
 * @property int $attempts
 * @property null|int $reserved_at
 */
class DatabaseJobRecord
{
    /**
     * Create a new job record instance.
     */
    public function __construct(
        protected stdClass $record
    ) {
    }

    /**
     * Increment the number of times the job has been attempted.
     */
    public function increment(): int
    {
        ++$this->record->attempts;

        return $this->record->attempts;
    }

    /**
     * Update the "reserved at" timestamp of the job.
     */
    public function touch(): int
    {
        $this->record->reserved_at = CarbonImmutable::now()->ceilSecond()->getTimestamp();

        return $this->record->reserved_at;
    }

    /**
     * Copy the underlying job information with the record.
     */
    public function __clone(): void
    {
        $this->record = clone $this->record;
    }

    /**
     * Dynamically access the underlying job information.
     */
    public function __get(string $key): mixed
    {
        return $this->record->{$key};
    }
}
