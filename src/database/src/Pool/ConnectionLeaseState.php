<?php

declare(strict_types=1);

namespace Hypervel\Database\Pool;

use Hypervel\Context\NonCopyableContext;

class ConnectionLeaseState implements NonCopyableContext
{
    public const string CONTEXT_KEY = '__database.leases';

    /** @var array<array-key, ConnectionLease> */
    public array $leases = [];
}
