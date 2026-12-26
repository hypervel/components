<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Connectors;

use Closure;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;

use function is_resource;
use function ssh2_connect;

class DirectConnector implements Connector
{
    /**
     * @param Closure(PendingConnection): array<string, mixed> $methodsResolver
     */
    public function __construct(
        protected Closure $methodsResolver,
    ) {
    }

    /**
     * Establish an SSH2 session for the pending connection.
     */
    public function connect(PendingConnection $connection, OperationContext $context): ConnectedSession
    {
        return new ConnectedSession($this->connectHost($connection, $connection->host(), $connection->getPort()));
    }

    /**
     * Establish an SSH2 session to an explicit host and port.
     */
    public function connectHost(PendingConnection $connection, string $host, int $port): mixed
    {
        $methods = ($this->methodsResolver)($connection);

        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        $session = $methods === [] ? @ssh2_connect($host, $port) : @ssh2_connect($host, $port, $methods);

        if (! is_resource($session)) {
            throw new ConnectionException("Unable to connect to SSH host [{$host}:{$port}].");
        }

        return $session;
    }
}
