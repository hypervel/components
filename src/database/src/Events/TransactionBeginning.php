<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

use Hypervel\Database\Connection;

class TransactionBeginning extends ConnectionEvent
{
    public readonly int $transactionLevel;

    public function __construct(Connection $connection)
    {
        parent::__construct($connection);

        $this->transactionLevel = $connection->transactionLevel();
    }
}
