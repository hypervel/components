<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

class TransactionBeginning extends ConnectionEvent
{
    /**
     * The transaction level when the connection dispatched the event, before any deferred delivery.
     */
    public ?int $transactionLevel = null;
}
