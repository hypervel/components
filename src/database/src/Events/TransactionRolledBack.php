<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

class TransactionRolledBack extends ConnectionEvent
{
    /**
     * The remaining transaction level at dispatch, or zero for an outer rollback.
     */
    public ?int $transactionLevel = null;
}
