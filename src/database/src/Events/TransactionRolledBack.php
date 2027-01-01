<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

use Hypervel\Database\Connection;

class TransactionRolledBack extends ConnectionEvent
{
    /**
     * @param int $transactionLevel levels remaining after the rollback, zero for the outermost transaction
     */
    public function __construct(Connection $connection, public readonly int $transactionLevel)
    {
        parent::__construct($connection);
    }
}
