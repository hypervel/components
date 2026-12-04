<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Connectors;

use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;

interface Connector
{
    /**
     * Establish an SSH2 session for the pending connection.
     */
    public function connect(PendingConnection $connection, OperationContext $context): ConnectedSession;
}
