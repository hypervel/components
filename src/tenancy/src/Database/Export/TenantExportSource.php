<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Export;

use Closure;
use Hypervel\Database\Connection;
use Hypervel\Support\CarbonImmutable;

readonly class TenantExportSource
{
    /**
     * Create the read boundary for one export delivery.
     */
    public function __construct(
        public CarbonImmutable $asOf,
        private Connection $writer,
        private ?Connection $replica,
        private ?string $commitId,
    ) {
    }

    /**
     * Read one group on a caught-up replica or on the writer.
     *
     * @template TResult
     * @param Closure(Connection): TResult $fetch
     * @return TResult
     */
    public function read(Closure $fetch): mixed
    {
        $replica = $this->replica;
        $commitId = $this->commitId;
        if ($replica !== null && $commitId !== null) {
            // A fetch can return null. Reserve an unwrapped null for a replica that is behind.
            $result = $replica->withPinnedSession(
                static fn () => $replica->hasCommitId($commitId) ? [$fetch($replica)] : null,
                reconnect: false,
            );
            if ($result !== null) {
                return $result[0];
            }
        }

        return $this->writer->usingWritePdo($fetch);
    }
}
