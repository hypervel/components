<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Drivers;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Connectors\BastionConnector;
use Hypervel\Ssh\Connectors\ConnectedSession;
use Hypervel\Ssh\Connectors\Connector;
use Hypervel\Ssh\Connectors\DirectConnector;
use Hypervel\Ssh\Connectors\JumpChain;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Contracts\KnownHostRepository;
use Hypervel\Ssh\Doctor;
use Hypervel\Ssh\Events\HostKeyAccepted;
use Hypervel\Ssh\Events\HostKeyMismatched;
use Hypervel\Ssh\Exceptions\AuthenticationException;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\HostKey\HostKeyMismatchException;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Ssh\Support\DispatchesSshEvents;
use Hypervel\Ssh\Support\StreamBridge;
use Hypervel\Ssh\Tunnel\Tunnel;
use Throwable;

use function array_reverse;
use function base64_encode;
use function constant;
use function defined;
use function getenv;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function rtrim;
use function ssh2_auth_agent;
use function ssh2_auth_password;
use function ssh2_auth_pubkey;
use function ssh2_disconnect;
use function ssh2_fingerprint;
use function ssh2_hostkey;
use function ssh2_send_eof;
use function str_contains;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;

class SwooleDriver implements Driver
{
    use DispatchesSshEvents;

    public function __construct(
        protected Doctor $doctor,
        protected Repository $config,
        protected Deadline $deadline,
        ?Dispatcher $events = null,
        protected ?KnownHostRepository $knownHosts = null,
    ) {
        $this->setEventDispatcher($events);
    }

    /**
     * Connect to the given pending SSH target.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection {
        $this->doctor->assertReady();

        $connectedSession = $this->deadline->run(
            fn () => $this->connectorFor($connection)->connect($connection, $context),
            $connectTimeout ?? $connection->getConnectTimeout() ?? $this->config->float('ssh.defaults.connect_timeout'),
            'connection'
        );
        $session = $connectedSession->session();

        try {
            $this->verifyHostKey($connection, $context, $session);

            if ($connection->credential() !== null) {
                $this->deadline->run(
                    fn () => $this->authenticate($connection, $session),
                    $authTimeout ?? $connection->getAuthTimeout() ?? $this->config->float('ssh.defaults.auth_timeout'),
                    'authentication'
                );
            }

            $connectionInstance = new Connection(
                session: $session,
                deadline: $this->deadline,
                target: $connection->targetIdentity(),
                captureOutputInEvents: $this->config->boolean('ssh.events.capture_output'),
                transferBufferSize: $this->config->integer('ssh.transfers.buffer_size'),
                remoteTemporaryDirectory: $this->config->string('ssh.transfers.remote_temp_dir'),
                events: $this->events,
            );

            foreach ($connectedSession->disconnectCallbacks() as $callback) {
                $connectionInstance->disconnecting($callback);
            }

            return $connectionInstance;
        } catch (Throwable $exception) {
            try {
                $this->cleanupConnectedSession($connectedSession);
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }
    }

    /**
     * Get the connector for the pending connection.
     */
    protected function connectorFor(PendingConnection $connection): Connector
    {
        $directConnector = new DirectConnector(fn (PendingConnection $target): array => $this->methodsFor($target));
        $jumpChain = new JumpChain($connection->bastions());

        if ($jumpChain->isEmpty()) {
            return $directConnector;
        }

        return new BastionConnector($this, $directConnector, $jumpChain, fn (Tunnel $tunnel): array => $this->bridgeTunnelToLocal($tunnel));
    }

    /**
     * Clean up a connected session that failed before it could be returned.
     */
    protected function cleanupConnectedSession(ConnectedSession $connectedSession): void
    {
        $firstException = null;

        if (is_resource($connectedSession->session())) {
            try {
                ssh2_disconnect($connectedSession->session());
            } catch (Throwable $exception) {
                $firstException = $exception;
            }
        }

        foreach (array_reverse($connectedSession->disconnectCallbacks()) as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Bridge an SSH tunnel to a loopback listener for ssh2_connect().
     *
     * @return array{0: string, 1: int, 2: callable}
     */
    protected function bridgeTunnelToLocal(Tunnel $tunnel): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if (! is_resource($server)) {
            throw new ConnectionException("Unable to create SSH bastion bridge: {$errorMessage} ({$errorCode}).");
        }

        $name = stream_socket_get_name($server, false);
        if (! is_string($name) || ! str_contains($name, ':')) {
            fclose($server);

            throw new ConnectionException('Unable to determine SSH bastion bridge address.');
        }

        $running = true;
        $cleanup = static function () use ($server, &$running): void {
            $running = false;

            if (is_resource($server)) {
                fclose($server);
            }
        };

        try {
            Coroutine::createOwned(function () use ($server, $tunnel, &$running): void {
                if (! $running) {
                    return;
                }

                // Swoole restores error reporting on coroutine switches, so this
                // suppresses only warnings from this accept call.
                $client = @stream_socket_accept($server, -1);

                if (! is_resource($client)) {
                    return;
                }

                try {
                    fclose($server);
                    $this->bridgeStreams($client, $tunnel->stream(), $running);
                } finally {
                    if (is_resource($client)) {
                        fclose($client);
                    }
                }
            }, static function (Closure $run) use ($cleanup): void {
                try {
                    $run();
                } finally {
                    $cleanup();
                }
            });
        } catch (Throwable $exception) {
            $cleanup();

            throw $exception;
        }

        $position = strrpos($name, ':');

        return [substr($name, 0, $position), (int) substr($name, $position + 1), $cleanup];
    }

    /**
     * Bridge two streams until either side closes.
     *
     * @param resource $left
     * @param resource $right
     */
    protected function bridgeStreams(mixed $left, mixed $right, bool &$running): void
    {
        StreamBridge::bridge(
            local: $left,
            remote: $right,
            readFailureMessage: 'Unable to read from SSH bastion bridge stream.',
            writeFailureMessage: 'Unable to write to SSH bastion bridge stream.',
            remoteEofFailureMessage: 'Unable to signal EOF on the SSH bastion bridge stream.',
            // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
            sendRemoteEof: fn (): bool => @ssh2_send_eof($right),
            exceptionClass: ConnectionException::class,
            shouldContinue: static function () use (&$running): bool {
                return $running;
            },
        );
    }

    /**
     * Authenticate the SSH session.
     */
    protected function authenticate(PendingConnection $connection, mixed $session): void
    {
        $username = $connection->username();
        if ($username === null || $username === '') {
            throw new AuthenticationException('An SSH username is required for authentication.');
        }

        $credential = $connection->credential();

        $authenticated = match (true) {
            $credential instanceof PrivateKeyCredential => $this->authenticateWithPrivateKey($session, $username, $credential),
            $credential instanceof PasswordCredential => $this->authenticateWithPassword($session, $username, $credential),
            $credential instanceof AgentCredential => $this->authenticateWithAgent($session, $username),
            default => throw new AuthenticationException('Unsupported SSH credential type.'),
        };

        if ($authenticated !== true) {
            throw new AuthenticationException("Authentication failed for SSH user [{$username}].");
        }
    }

    /**
     * Authenticate with a private key.
     */
    protected function authenticateWithPrivateKey(mixed $session, string $username, PrivateKeyCredential $credential): bool
    {
        $privateKey = $credential->privateKey()->toOpenSsh();
        $publicKey = $credential->publicKey()->toOpenSsh();

        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        return @ssh2_auth_pubkey($session, $username, $publicKey, $privateKey) === true;
    }

    /**
     * Authenticate with a password.
     */
    protected function authenticateWithPassword(mixed $session, string $username, PasswordCredential $credential): bool
    {
        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        return @ssh2_auth_password($session, $username, $credential->password()) === true;
    }

    /**
     * Authenticate with the worker process SSH agent.
     */
    protected function authenticateWithAgent(mixed $session, string $username): bool
    {
        if (! getenv('SSH_AUTH_SOCK')) {
            throw new AuthenticationException('Agent authentication requires SSH_AUTH_SOCK to be set before the worker starts.');
        }

        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        return @ssh2_auth_agent($session, $username) === true;
    }

    protected function verifyHostKey(PendingConnection $connection, OperationContext $context, mixed $session): void
    {
        if ($connection->hostKeyVerifier() !== null) {
            $actual = $this->hostKeyFingerprint($session);
            $keyType = $this->hostKeyType($session);

            if (($connection->hostKeyVerifier())($actual, $connection) !== true) {
                $this->dispatchIfListening(HostKeyMismatched::class, fn () => new HostKeyMismatched(
                    operationId: $context->operationId,
                    target: $connection->targetIdentity(),
                    expected: null,
                    actual: $actual,
                    keyType: $keyType,
                    correlationId: $context->correlationId,
                ));

                throw new ConnectionException("Custom host-key verification rejected [{$connection->host()}:{$connection->getPort()}].");
            }

            return;
        }

        $policy = $connection->hostKeyPolicy()
            ?? ($connection->hostKeyFingerprint() !== null
                ? HostKeyPolicy::Strict
                : $this->config->enum('ssh.host_key.policy', HostKeyPolicy::class));

        if ($policy === HostKeyPolicy::None) {
            return;
        }

        $knownHosts = $this->knownHosts;

        if ($policy === HostKeyPolicy::AcceptNew && $knownHosts === null) {
            throw new ConnectionException(
                "Accept-new host-key verification requires a persistent known-host repository for [{$connection->host()}:{$connection->getPort()}]."
            );
        }

        $actual = $this->hostKeyFingerprint($session);
        $keyType = $this->hostKeyType($session);
        $expected = $connection->hostKeyFingerprint() ?? $knownHosts?->find($connection);

        if ($expected === null && $policy === HostKeyPolicy::Strict) {
            throw new ConnectionException("Strict host-key verification requires a stored fingerprint for [{$connection->host()}:{$connection->getPort()}].");
        }

        if ($expected === null) {
            $knownHosts->store($connection, $actual);
            $this->dispatchIfListening(HostKeyAccepted::class, fn () => new HostKeyAccepted(
                operationId: $context->operationId,
                target: $connection->targetIdentity(),
                fingerprint: $actual,
                keyType: $keyType,
                correlationId: $context->correlationId,
            ));

            return;
        }

        if (! $expected->equals($actual)) {
            $this->dispatchIfListening(HostKeyMismatched::class, fn () => new HostKeyMismatched(
                operationId: $context->operationId,
                target: $connection->targetIdentity(),
                expected: $expected,
                actual: $actual,
                keyType: $keyType,
                correlationId: $context->correlationId,
            ));

            throw new HostKeyMismatchException(
                host: $connection->host(),
                port: $connection->getPort(),
                username: $connection->username(),
                expected: $expected,
                actual: $actual,
                keyType: $keyType,
            );
        }
    }

    /**
     * Get the server host-key fingerprint.
     */
    protected function hostKeyFingerprint(mixed $session): HostKeyFingerprint
    {
        $fingerprint = ssh2_fingerprint($session, SSH2_FINGERPRINT_SHA256 | SSH2_FINGERPRINT_RAW);

        if (! is_string($fingerprint)) {
            throw new ConnectionException('Unable to read the SSH host-key fingerprint.');
        }

        return HostKeyFingerprint::fromSha256(rtrim(base64_encode($fingerprint), '='));
    }

    /**
     * Get the server host-key type.
     */
    protected function hostKeyType(mixed $session): ?HostKeyType
    {
        $hostKey = ssh2_hostkey($session);

        if (! is_array($hostKey) || ! isset($hostKey['type']) || ! is_int($hostKey['type'])) {
            return null;
        }

        return $this->hostKeyTypeFromLibssh2($hostKey['type']);
    }

    /**
     * Map libssh2 host-key type constants to package host-key algorithms.
     */
    protected function hostKeyTypeFromLibssh2(int $type): ?HostKeyType
    {
        $types = [
            'SSH2_HOSTKEY_TYPE_RSA' => HostKeyType::Rsa,
            'SSH2_HOSTKEY_TYPE_DSS' => HostKeyType::Dss,
            'SSH2_HOSTKEY_TYPE_ECDSA_256' => HostKeyType::EcdsaSha2Nistp256,
            'SSH2_HOSTKEY_TYPE_ECDSA_384' => HostKeyType::EcdsaSha2Nistp384,
            'SSH2_HOSTKEY_TYPE_ECDSA_521' => HostKeyType::EcdsaSha2Nistp521,
            'SSH2_HOSTKEY_TYPE_ED25519' => HostKeyType::Ed25519,
        ];

        foreach ($types as $constant => $hostKeyType) {
            if (defined($constant) && constant($constant) === $type) {
                return $hostKeyType;
            }
        }

        return null;
    }

    /**
     * Build ext-ssh2 methods for the effective algorithm policy.
     *
     * @return array<string, mixed>
     */
    protected function methodsFor(PendingConnection $connection): array
    {
        $algorithms = $connection->getAlgorithms()
            ?? SshAlgorithms::fromArray($this->config->array('ssh.algorithms'));

        return $algorithms?->toMethodsArray() ?? [];
    }
}
