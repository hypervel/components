<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use DateTimeInterface;

interface PrunableBatchRepository extends BatchRepository
{
    /**
     * Prune all of the entries older than the given date.
     */
    public function prune(DateTimeInterface $before): int;

    /**
     * Prune all of the unfinished entries older than the given date.
     */
    public function pruneUnfinished(DateTimeInterface $before): int;

    /**
     * Prune all of the cancelled entries older than the given date.
     */
    public function pruneCancelled(DateTimeInterface $before): int;
}
