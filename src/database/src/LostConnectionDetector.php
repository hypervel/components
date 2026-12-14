<?php

declare(strict_types=1);

namespace Hypervel\Database;

use ErrorException;
use Hypervel\Contracts\Database\LostConnectionDetector as LostConnectionDetectorContract;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use PDOException;
use Throwable;

use function preg_match;

class LostConnectionDetector implements LostConnectionDetectorContract
{
    /**
     * The callback that should be used to detect additional lost connections.
     *
     * @var null|(callable(Throwable): bool)
     */
    protected static mixed $detectUsingCallback = null;

    /**
     * Determine if the given exception was caused by a lost connection.
     */
    public function causedByLostConnection(Throwable $e): bool
    {
        // Callbacks receive the caller's exception; only the default classification ignores query context.
        if (static::$detectUsingCallback !== null && (static::$detectUsingCallback)($e)) {
            return true;
        }

        // Query context includes application SQL and bindings, not just the failure message.
        while ($e instanceof QueryException && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        $message = $e->getMessage();

        // mysqlnd can report protocol and TLS failures as PHP warnings even in exception mode.
        if ($e instanceof ErrorException) {
            if (Str::startsWith($message, [
                'Packets out of order. Expected',
                'Error while sending',
            ])) {
                return true;
            }

            // Only native PDO TLS warnings may use the connection-loss reasons below.
            if (! preg_match('/^PDO(?:Statement)?::\w+\(\): SSL(?:: | operation failed with code )/', $message)) {
                return false;
            }
        } elseif (! $e instanceof PDOException && ! $e instanceof LostConnectionException) {
            return false;
        }

        return Str::contains($message, [
            'server has gone away',
            'Server has gone away',
            'no connection to the server',
            'Lost connection',
            'is dead or not enabled',
            'Error while sending',
            'decryption failed or bad record mac',
            'server closed the connection unexpectedly',
            'SSL connection has been closed unexpectedly',
            'Error writing data to the connection',
            'Resource deadlock avoided',
            'Transaction() on null',
            'child connection forced to terminate due to client_idle_limit',
            'query_wait_timeout',
            'reset by peer',
            'Physical connection is not usable',
            'TCP Provider: Error code 0x68',
            'ORA-03114',
            'Packets out of order. Expected',
            'Adaptive Server connection failed',
            'Communication link failure',
            'connection is no longer usable',
            'Login timeout expired',
            'SQLSTATE[HY000] [2002] Connection refused',
            'running with the --read-only option so it cannot execute this statement',
            'The connection is broken and recovery is not possible. The connection is marked by the client driver as unrecoverable. No attempt was made to restore the connection.',
            'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo failed: Try again',
            'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo failed: Name or service not known',
            'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for',
            'SSL SYSCALL error: EOF detected',
            'SSL error: unexpected eof',
            'SQLSTATE[HY000] [2002] Connection timed out',
            'SSL: Connection timed out',
            'SQLSTATE[HY000]: General error: 1105 The last transaction was aborted due to Seamless Scaling. Please retry.',
            'Temporary failure in name resolution',
            'SQLSTATE[08S01]: Communication link failure',
            'SQLSTATE[08006] [7] could not connect to server: Connection refused Is the server running on host',
            'SQLSTATE[HY000]: General error: 7 SSL SYSCALL error: No route to host',
            'The client was disconnected by the server because of inactivity. See wait_timeout and interactive_timeout for configuring this behavior.',
            'SQLSTATE[08006] [7] could not translate host name',
            'TCP Provider: Error code 0x274C',
            'SQLSTATE[HY000] [2002] No such file or directory',
            'SSL: Operation timed out',
            'Reason: Server is in script upgrade mode. Only administrator can connect at this time.',
            'Unknown $curl_error_code: 77',
            'SSL: Handshake timed out',
            'SSL error: sslv3 alert unexpected message',
            'SSL error: ssl/tls alert unexpected message',
            'unrecognized SSL error code:',
            'SQLSTATE[HY000] [1045] Access denied for user',
            'SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it',
            'SQLSTATE[HY000] [2002] A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond',
            'SQLSTATE[HY000] [2002] Network is unreachable',
            'SQLSTATE[HY000] [2002] The requested address is not valid in its context',
            'SQLSTATE[HY000] [2002] A socket operation was attempted to an unreachable network',
            'SQLSTATE[HY000] [2002] Operation now in progress',
            'SQLSTATE[HY000] [2002] Operation in progress',
            'SQLSTATE[HY000]: General error: 3989',
            'went away',
            'No such file or directory',
            'server is shutting down',
            'failed to connect to',
            'Channel connection is closed',
            'Connection lost',
            'Broken pipe',
            'SQLSTATE[25006]: Read only sql transaction: 7',
            'failed: Connection refused',

            // PlanetScale MySQL / Vitess related things...
            'vtgate connection error: no healthy endpoints',
            'primary is not serving, there may be a reparent operation in progress',
            'current keyspace is being resharded',
            'no healthy tablet available',
            'transaction pool connection limit exceeded',
            'SSL operation failed with code 5',
            'vttablet: rpc error: code = Canceled desc = QueryList.TerminateAll()',

            // PlanetScale PostgreSQL / pg_bouncer related things...
            'no primary available for branch',
            'no replica available for branch',
            'no running members available for branch',
            'failed to connect to upstream',
            'failed to send startup message',
            'failed to read startup message',
            'canceling statement due to conflict with recovery',
        ]);
    }

    /**
     * Register a callback to detect additional lost connections.
     *
     * The callback persists for the worker lifetime and affects every detector instance.
     *
     * @param null|(callable(Throwable): bool) $callback
     */
    #[BootOnly]
    public static function detectUsing(?callable $callback): void
    {
        static::$detectUsingCallback = $callback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$detectUsingCallback = null;
    }
}
