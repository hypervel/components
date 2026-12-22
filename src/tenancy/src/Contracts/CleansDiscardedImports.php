<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

/**
 * Clean resources staged by a failed import as well as those owned by a purged tenant.
 *
 * On automatic discard, remove only work owned by the unfinished import.
 */
interface CleansDiscardedImports extends TenantExternalStateCleaner
{
}
