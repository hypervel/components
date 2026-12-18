<?php

declare(strict_types=1);

namespace Hypervel\Scout\Contracts;

/**
 * Marker contract for external engines that enforce Scout's partitioned search and write boundaries.
 *
 * Implementations must compile Builder constraints without allowing native filter options
 * to weaken them, pass every indexed document through Scout::prepareSearchableDocument(),
 * and pass any engine-owned index creation or schema settings through Scout::prepareIndexSettings().
 */
interface PreparesPartitionedSearch
{
}
