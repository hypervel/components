<?php

declare(strict_types=1);

namespace Hypervel\Scout\Contracts;

use DateTimeInterface;
use Hypervel\Scout\ScopedSearchKey;

/**
 * Contract for engines that issue short-lived scoped search keys for direct client search.
 */
interface IssuesScopedSearchKeys
{
    /**
     * Issue a short-lived search key restricted to one filter value and index set.
     *
     * Returned configuration must contain only public client connection settings.
     *
     * @param non-empty-list<string> $indexes
     */
    public function scopedSearchKey(
        string $filterField,
        string $filterValue,
        array $indexes,
        DateTimeInterface $expiresAt,
    ): ScopedSearchKey;
}
