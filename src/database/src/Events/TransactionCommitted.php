<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

class TransactionCommitted extends ConnectionEvent
{
    /**
     * The remaining transaction level at dispatch, or zero for an outer commit.
     */
    public ?int $transactionLevel = null;
}
