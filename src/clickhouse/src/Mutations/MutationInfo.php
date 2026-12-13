<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Mutations;

use Hypervel\Contracts\Container\Transient;

readonly class MutationInfo implements Transient
{
    /**
     * Capture one node's native mutation status without inferring completion.
     */
    public function __construct(
        public string $id,
        public string $database,
        public string $table,
        public string $command,
        public string $createdAt,
        public string $finishedAt,
        public int $partsToDo,
        public bool $isDone,
        public bool $isKilled,
        public string $latestFailedPart,
        public string $latestFailTime,
        public string $latestFailReason,
        public string $latestFailErrorCodeName,
    ) {
    }
}
