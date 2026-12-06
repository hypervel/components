<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Connectors;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Tunnel\Tunnel;
use Throwable;

class BastionConnector implements Connector
{
    /**
     * @param Closure(Tunnel): array{0: string, 1: int, 2: callable} $bridgeFactory
     */
    public function __construct(
        protected Driver $driver,
        protected DirectConnector $directConnector,
        protected JumpChain $jumpChain,
        protected Closure $bridgeFactory,
    ) {
    }

    /**
     * Establish an SSH2 session through the configured jump chain.
     */
    public function connect(PendingConnection $connection, OperationContext $context): ConnectedSession
    {
        $lastBastion = $this->jumpChain->last();

        // Preceding hops connect before the last bastion's existing nested route.
        $lastBastion->withBastions([
            ...$this->jumpChain->preceding(),
            ...$lastBastion->bastions(),
        ]);
        $bastionSession = null;
        $tunnel = null;
        $cleanup = null;
        $connectingDestination = false;

        try {
            $bastionSession = $this->driver->connect($lastBastion, $context);
            $tunnel = $bastionSession->tunnel($context, $connection->host(), $connection->getPort());
            [$host, $port, $cleanup] = ($this->bridgeFactory)($tunnel);
            $connectingDestination = true;
            $session = $this->directConnector->connectHost($connection, $host, $port);
        } catch (Throwable $exception) {
            if ($cleanup !== null) {
                try {
                    $cleanup();
                } catch (Throwable $cleanupException) {
                    $exception = Coroutine::preferCancellation($exception, $cleanupException);
                }
            }

            if ($tunnel !== null) {
                try {
                    $tunnel->close();
                } catch (Throwable $cleanupException) {
                    $exception = Coroutine::preferCancellation($exception, $cleanupException);
                }
            }

            if ($bastionSession !== null) {
                try {
                    $bastionSession->disconnect();
                } catch (Throwable $cleanupException) {
                    $exception = Coroutine::preferCancellation($exception, $cleanupException);
                }
            }

            throw $connectingDestination && $exception instanceof ConnectionException
                ? new ConnectionException(
                    "Unable to connect to SSH host [{$connection->host()}:{$connection->getPort()}] through bastion [{$lastBastion->host()}:{$lastBastion->getPort()}].",
                    previous: $exception,
                )
                : $exception;
        }

        return new ConnectedSession($session, [
            function () use ($cleanup, $tunnel, $bastionSession): void {
                $firstException = null;

                try {
                    $cleanup();
                } catch (Throwable $exception) {
                    $firstException = $exception;
                }

                try {
                    $tunnel->close();
                } catch (Throwable $exception) {
                    $firstException = Coroutine::preferCancellation($firstException, $exception);
                }

                try {
                    $bastionSession->disconnect();
                } catch (Throwable $exception) {
                    $firstException = Coroutine::preferCancellation($firstException, $exception);
                }

                if ($firstException !== null) {
                    throw $firstException;
                }
            },
        ]);
    }
}
