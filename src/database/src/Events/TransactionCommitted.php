<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

use Hypervel\Database\Connection;

class TransactionCommitted extends ConnectionEvent
{
    /**
     * @param int $transactionLevel levels remaining after the commit, zero for the outermost transaction
     */
    public function __construct(Connection $connection, public readonly int $transactionLevel)
    {
        parent::__construct($connection);
    }
}
