<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Contracts;

use Hypervel\Ssh\Connection;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;

interface Driver
{
    /**
     * Connect to the given pending SSH target.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection;
}
