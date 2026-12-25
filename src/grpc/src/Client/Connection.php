<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Client;

use Closure;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Engine\Http\V2\ClientInterface;
use Hypervel\Contracts\Engine\Http\V2\ResponseInterface;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Engine\Exceptions\Http2StreamException;
use Hypervel\Engine\Exceptions\Http2StreamFailure;
use Hypervel\Grpc\Exceptions\ConnectionException;
use Hypervel\Grpc\Exceptions\ProtocolException;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Protocol\Deadline;
use Hypervel\Grpc\Status;
use Hypervel\Grpc\StatusCode;
use Hypervel\Support\FailureReporter;
use LogicException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_keys;
use function assert;
use function current;
use function min;
use function next;
use function spl_object_id;

/**
 * @internal
 */
final class Connection
{
    private ?ClientInterface $client = null;

    private bool $sendLocked = false;

    /** @var array<int, Channel<true>> */
    private array $sendWaiters = [];

    private ?StreamState $pendingState = null;

    /** @var array<int, StreamState> */
    private array $activeStates = [];

    /** @var array<int, true> */
    private array $abandonedStreamIds = [];

    private bool $receiving = false;

    private ?int $receiverCoroutineId = null;

    private bool $retiring = false;

    // Swoole coroutines switch cooperatively, so each control-transfer boundary rechecks this flag.
    private bool $closed = false;

    private bool $closedAfterRetirement = false;

    private bool $retirementNotified = false;

    private int $nativeWriteEpoch = 0;

    private bool $nativeWriteInFlight = false;

    private ?ConnectionException $disconnectFailure = null;

    /** @var null|Closure(self): void */
    private ?Closure $onRetired;

    /**
     * Create a reusable HTTP/2 connection slot.
     *
     * @param array<string, mixed> $settings
     * @param null|Closure(self): void $onRetired
     */
    public function __construct(
        private readonly ClientFactoryInterface $clientFactory,
        private readonly Endpoint $endpoint,
        private readonly float $connectTimeout,
        private readonly float $writeTimeout,
        private readonly array $settings = [],
        ?Closure $onRetired = null,
    ) {
        $this->onRetired = $onRetired;
    }

    /**
     * Start one HTTP/2 stream and route its response asynchronously.
     *
     * Returns false without modifying the stream state when the connection
     * retired or started draining before sending the request.
     */
    public function start(Closure $requestFactory, StreamState $state, Deadline $deadline): bool
    {
        ConnectionResolver::releaseIdleConnections();

        if ($state->isAbandoned()) {
            return true;
        }

        if (! $this->acquireSendSemaphore($deadline, $state)) {
            if ($state->isAbandoned()) {
                return true;
            }

            if ($deadline->expired()) {
                $state->failWithStatus($this->deadlineStatus());

                return true;
            }

            if ($this->closedAfterRetirement) {
                return false;
            }

            $state->fail($this->closedException());

            return true;
        }

        $thrown = null;

        try {
            if ($state->isAbandoned()) {
                return true;
            }

            if ($this->closed) {
                if ($this->closedAfterRetirement) {
                    return false;
                }

                $state->fail($this->closedException());

                return true;
            }

            if ($this->retiring || $this->isClientDraining()) {
                $this->retiring = true;

                return false;
            }

            if ($deadline->expired()) {
                $state->failWithStatus($this->deadlineStatus());

                return true;
            }

            $wasConnected = $this->client !== null && $this->client->isConnected();

            try {
                $client = $this->connectedClient($deadline);
            } catch (Throwable $throwable) {
                if (FrameworkCoroutine::causedByCancellation($throwable)) {
                    $this->terminateAfterCancellation(
                        $throwable,
                        'Unable to connect to the gRPC server.',
                    );
                }

                if ($throwable instanceof RpcException) {
                    $state->failWithStatus($throwable->status());

                    return true;
                }

                $failure = $this->connectionException(
                    $throwable,
                    'Unable to connect to the gRPC server.',
                );

                if ($deadline->expired()) {
                    $state->failWithStatus($this->deadlineStatus());
                } else {
                    $state->fail($failure);
                }

                $this->terminateWhileLocked($failure);

                return true;
            }

            if ($state->isAbandoned()) {
                return true;
            }

            if ($deadline->expired()) {
                $state->failWithStatus($this->deadlineStatus());

                return true;
            }

            try {
                $request = $requestFactory();
            } catch (RpcException $exception) {
                $state->failWithStatus($exception->status());

                return true;
            }

            if ($this->pendingState !== null) {
                $failure = new ConnectionException(
                    $this->endpoint->peer,
                    'The gRPC connection already has a pending stream registration.',
                );
                $state->fail($failure);
                $this->terminateWhileLocked($failure);

                return true;
            }

            try {
                $operationTimeout = $this->operationTimeout($deadline);
            } catch (RpcException $exception) {
                $state->failWithStatus($exception->status());

                return true;
            }

            $state->onAbandon($this->abandonState(...));
            $this->pendingState = $state;
            ++$this->nativeWriteEpoch;
            $this->nativeWriteInFlight = true;

            try {
                $streamId = $client->send($request, $operationTimeout);
            } catch (Throwable $throwable) {
                if (FrameworkCoroutine::causedByCancellation($throwable)) {
                    $this->terminateAfterCancellation(
                        $throwable,
                        'Unable to start the gRPC call.',
                    );
                }

                if (! $throwable instanceof Http2StreamException) {
                    $this->failUnverifiedSendWhileLocked($client, $state, $deadline, $throwable);

                    return true;
                }

                if ($throwable->reason === Http2StreamFailure::Draining) {
                    $this->pendingState = null;
                    $state->onAbandon(null);

                    if ($wasConnected) {
                        $this->retiring = true;

                        return false;
                    }

                    $failure = $this->connectionException(
                        $throwable,
                        'Unable to start the gRPC call.',
                    );

                    if ($deadline->expired()) {
                        $state->failWithStatus($this->deadlineStatus(), abandon: false);
                    } else {
                        $state->fail($failure);
                    }

                    $this->terminateWhileLocked($failure);

                    return true;
                }

                if ($throwable->reason === Http2StreamFailure::StreamLimitReached) {
                    $this->pendingState = null;

                    if ($deadline->expired()) {
                        $state->failWithStatus($this->deadlineStatus(), abandon: false);
                    } else {
                        $state->fail($this->connectionException(
                            $throwable,
                            'Unable to start the gRPC call.',
                        ));
                    }

                    if ($this->activeStates === []) {
                        $this->retiring = true;
                    }

                    return true;
                }

                assert($throwable->streamId !== null);
                $streamId = $throwable->streamId;

                if ($throwable->reason === Http2StreamFailure::Disconnected) {
                    $this->retiring = true;
                    $this->disconnectFailure ??= $this->connectionException(
                        $throwable,
                        'Unable to start the gRPC call.',
                    );
                }
            } finally {
                $this->nativeWriteInFlight = false;
                ++$this->nativeWriteEpoch;
            }

            $attachedStreamId = $state->streamId();

            if ($attachedStreamId === null) {
                $this->attachState($state, $streamId);
            } elseif ($attachedStreamId !== $streamId) {
                $failure = new ConnectionException(
                    $this->endpoint->peer,
                    "The HTTP/2 stream identifier mismatch [{$attachedStreamId}] != [{$streamId}].",
                );

                // Only the pending attachment is untrusted. Correctly matched completed
                // streams on the same connection retain their settled results.
                $state->discardAndFail($failure);
                $this->terminateWhileLocked($failure);

                return true;
            }

            $this->pendingState = null;

            if ($client->isDraining() || ! $client->isConnected()) {
                $this->retiring = true;
            }

            if ($deadline->expired() && ! $state->isComplete()) {
                $state->failWithStatus($this->deadlineStatus());

                if ($this->closed) {
                    return true;
                }

                if ($this->activeStates === []) {
                    $this->closeRetiredWhileLocked(new ConnectionException(
                        $this->endpoint->peer,
                        'The gRPC connection was retired after a call deadline elapsed.',
                    ));

                    return true;
                }
            }

            if (! $this->retiring || $this->activeStates !== []) {
                $this->startReceiverOrTerminate();
            }

            return true;
        } catch (Throwable $throwable) {
            $thrown = $throwable;

            throw $throwable;
        } finally {
            $this->releaseSendSemaphore($thrown);
        }
    }

    /**
     * Write framed data to an accepted HTTP/2 stream.
     */
    public function write(
        StreamState $state,
        string $frame,
        bool $end,
        Deadline $deadline,
    ): void {
        if (! $this->acquireSendSemaphore($deadline)) {
            $this->throwSettledWriteOutcome($state);

            if ($deadline->expired()) {
                $state->failWithStatus($this->deadlineStatus());

                throw $this->deadlineException();
            }

            throw $this->closedException();
        }

        $awaitStreamOutcome = false;
        $thrown = null;

        try {
            $this->throwSettledWriteOutcome($state);

            if ($this->closed) {
                throw $this->closedException();
            }

            if ($deadline->expired()) {
                $state->failWithStatus($this->deadlineStatus());

                throw $this->deadlineException();
            }

            $streamId = $state->streamId();

            if ($streamId === null || ($this->activeStates[$streamId] ?? null) !== $state) {
                throw new LogicException('The gRPC call no longer owns an active HTTP/2 stream.');
            }

            $client = $this->client;

            if ($client === null) {
                $failure = new ConnectionException(
                    $this->endpoint->peer,
                    'The gRPC connection is no longer connected.',
                );
                $this->terminateWhileLocked($failure);

                throw $failure;
            }

            if (! $client->isConnected()) {
                $this->retiring = true;
                $this->disconnectFailure ??= new ConnectionException(
                    $this->endpoint->peer,
                    'The gRPC connection is no longer connected.',
                );
                $this->startReceiverOrTerminate();
                $awaitStreamOutcome = true;
            } else {
                $awaitStreamOutcome = $this->writeFrameWhileLocked(
                    $client,
                    $state,
                    $streamId,
                    $frame,
                    $end,
                    $deadline,
                );
            }
        } catch (Throwable $throwable) {
            $thrown = $throwable;

            throw $throwable;
        } finally {
            $this->releaseSendSemaphore($thrown);
        }

        if ($awaitStreamOutcome) {
            $state->status();

            throw new LogicException('The gRPC call no longer owns an active HTTP/2 stream.');
        }
    }

    /**
     * Determine whether this connection can accept a new call.
     */
    public function isAccepting(): bool
    {
        return ! $this->closed && ! $this->retiring && ! $this->isClientDraining();
    }

    /**
     * Determine whether this connection has terminated.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Retire this connection from accepting new calls.
     */
    public function retire(): void
    {
        if ($this->closed) {
            return;
        }

        $this->retiring = true;

        if ($this->sendLocked || $this->pendingState !== null || $this->activeStates !== []) {
            return;
        }

        $this->sendLocked = true;
        $this->releaseSendSemaphore();
    }

    /**
     * Close the connection and fail every incomplete call.
     */
    public function close(): void
    {
        $this->closedAfterRetirement = false;

        if ($this->closed) {
            return;
        }

        if (! $this->acquireSendSemaphore()) {
            $this->closedAfterRetirement = false;

            return;
        }

        try {
            if ($this->closed) {
                return;
            }

            $this->terminateWhileLocked(
                new ConnectionException(
                    $this->endpoint->peer,
                    'The gRPC connection was closed.',
                ),
                rethrowCloseFailure: true,
            );
        } finally {
            $this->releaseSendSemaphore();
        }
    }

    /**
     * Write one frame to an active stream while holding the send semaphore.
     */
    private function writeFrameWhileLocked(
        ClientInterface $client,
        StreamState $state,
        int $streamId,
        string $frame,
        bool $end,
        Deadline $deadline,
    ): bool {
        try {
            $operationTimeout = $this->operationTimeout($deadline);
        } catch (RpcException $exception) {
            $state->failWithStatus($exception->status());

            throw $exception;
        }

        ++$this->nativeWriteEpoch;
        $this->nativeWriteInFlight = true;

        try {
            $client->write(
                $streamId,
                $frame,
                $end,
                $operationTimeout,
            );
        } catch (Throwable $throwable) {
            if (FrameworkCoroutine::causedByCancellation($throwable)) {
                $this->terminateAfterCancellation(
                    $throwable,
                    'Unable to write the gRPC request message.',
                );
            }

            if ($throwable instanceof Http2StreamException) {
                if ($throwable->streamId !== $streamId) {
                    $this->failWriteWhileLocked($state, $deadline, $throwable);
                }

                return $this->handleDeferredWriteFailureWhileLocked(
                    $client,
                    $state,
                    $deadline,
                    $throwable,
                    $throwable->reason === Http2StreamFailure::Disconnected,
                );
            }

            if (! $client->isConnected()) {
                return $this->handleDeferredWriteFailureWhileLocked(
                    $client,
                    $state,
                    $deadline,
                    $throwable,
                    true,
                );
            }

            $this->failWriteWhileLocked($state, $deadline, $throwable);
        } finally {
            $this->nativeWriteInFlight = false;
            ++$this->nativeWriteEpoch;
        }

        if ($client->isDraining() || ! $client->isConnected()) {
            $this->retiring = true;
        }

        if ($deadline->expired() && ! $state->isComplete()) {
            $state->failWithStatus($this->deadlineStatus());

            throw $this->deadlineException();
        }

        return false;
    }

    /**
     * Handle a send failure that did not recover a verified native stream identifier.
     */
    private function failUnverifiedSendWhileLocked(
        ClientInterface $client,
        StreamState $state,
        Deadline $deadline,
        Throwable $throwable,
    ): void {
        $failure = $this->connectionException(
            $throwable,
            'Unable to start the gRPC call.',
        );
        $attachedStreamId = $state->streamId();
        $wasIncomplete = ! $state->isComplete();
        $this->pendingState = null;

        if ($attachedStreamId !== null) {
            unset($this->activeStates[$attachedStreamId]);

            if ($wasIncomplete) {
                $this->abandonedStreamIds[$attachedStreamId] = true;
            }

            // Without a verified native stream ID, any early response claimed by the
            // pending state could belong to another stream and cannot be trusted.
            $state->discardAndFail($failure);
        } elseif ($deadline->expired()) {
            $state->failWithStatus($this->deadlineStatus(), abandon: false);
        } else {
            $state->fail($failure);
        }

        if (! $client->isConnected() && $this->activeStates !== []) {
            $this->retiring = true;
            $this->disconnectFailure ??= $failure;
            $this->startReceiverOrTerminate();

            return;
        }

        $this->terminateWhileLocked($failure);
    }

    /**
     * Route a closed-stream or disconnected write through the receiver to preserve queued results.
     */
    private function handleDeferredWriteFailureWhileLocked(
        ClientInterface $client,
        StreamState $state,
        Deadline $deadline,
        Throwable $throwable,
        bool $disconnected,
    ): bool {
        if ($disconnected || $client->isDraining() || ! $client->isConnected()) {
            $this->retiring = true;
        }

        if ($disconnected) {
            $this->disconnectFailure ??= $this->connectionException(
                $throwable,
                'Unable to write the gRPC request message.',
            );
        }

        if ($deadline->expired()) {
            if (! $state->isComplete()) {
                $state->failWithStatus($this->deadlineStatus());
            }

            if (! $this->retiring || $this->activeStates !== []) {
                $this->startReceiverOrTerminate();
            }

            throw $this->deadlineException();
        }

        $this->startReceiverOrTerminate();

        return true;
    }

    /**
     * Terminate the connection on a synchronous native write failure.
     */
    private function failWriteWhileLocked(
        StreamState $state,
        Deadline $deadline,
        Throwable $throwable,
    ): never {
        $failure = $this->connectionException(
            $throwable,
            'Unable to write the gRPC request message.',
        );

        if ($deadline->expired()) {
            $state->failWithStatus($this->deadlineStatus());
            $this->terminateWhileLocked($failure);

            throw $this->deadlineException();
        }

        $this->terminateWhileLocked($failure);

        throw $failure;
    }

    /**
     * Determine whether the underlying client is draining peer work.
     */
    private function isClientDraining(): bool
    {
        return $this->client !== null && (
            $this->client->isDraining()
            || (
                ! $this->client->isConnected()
                && (
                    $this->activeStates !== []
                    || $this->abandonedStreamIds !== []
                    || $this->pendingState !== null
                )
            )
        );
    }

    /**
     * Start the receive coroutine or terminate the connection if startup fails.
     */
    private function startReceiverOrTerminate(): void
    {
        try {
            $this->startReceiver();
        } catch (Throwable $throwable) {
            if (FrameworkCoroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            $this->terminateWhileLocked($this->connectionException(
                $throwable,
                'Unable to start the gRPC response receiver.',
            ));
        }
    }

    /**
     * Resolve an existing connected engine client or create one lazily.
     */
    private function connectedClient(Deadline $deadline): ClientInterface
    {
        if ($this->client !== null && $this->client->isConnected()) {
            return $this->client;
        }

        if ($this->activeStates !== []) {
            throw new ConnectionException(
                $this->endpoint->peer,
                'The multiplexed gRPC connection disconnected with active calls.',
            );
        }

        $remainingSeconds = $deadline->remainingSeconds();

        if ($remainingSeconds === 0.0) {
            throw $this->deadlineException();
        }

        $settings = [
            'connect_timeout' => $remainingSeconds === null
                ? $this->connectTimeout
                : min($this->connectTimeout, $remainingSeconds),
            'write_timeout' => $remainingSeconds === null
                ? $this->writeTimeout
                : min($this->writeTimeout, $remainingSeconds),
            ...$this->settings,
        ];

        $this->client = $this->clientFactory->make(
            $this->endpoint->host,
            $this->endpoint->port,
            $this->endpoint->tls,
            $settings,
        );

        return $this->client;
    }

    /**
     * Attach a state to its native stream identifier.
     */
    private function attachState(StreamState $state, int $streamId): void
    {
        $state->attachStream($streamId);

        if ($state->isAbandoned()) {
            $this->abandonedStreamIds[$streamId] = true;
            $this->retiring = true;

            return;
        }

        $this->activeStates[$streamId] = $state;
    }

    /**
     * Start the one receive coroutine when this connection has work.
     */
    private function startReceiver(): void
    {
        if (
            $this->receiving
            || $this->closed
            || ($this->activeStates === [] && $this->abandonedStreamIds === [])
        ) {
            return;
        }

        $this->receiving = true;

        try {
            // @phpstan-ignore hypervel.rawCoroutine (receive() contains cancellation and receiver failures as the terminal owner)
            Coroutine::create(function (): void {
                $this->receiverCoroutineId = Coroutine::id();
                $this->receive();
            });
        } catch (CoroutineCreateException $exception) {
            $this->receiving = false;
            $this->receiverCoroutineId = null;

            throw $exception;
        }
    }

    /**
     * Receive and route response events until the connection becomes quiescent.
     */
    private function receive(): void
    {
        try {
            while (! $this->closed) {
                try {
                    $client = $this->client;

                    if ($client === null) {
                        return;
                    }

                    $writeEpoch = $this->nativeWriteEpoch;
                    $response = $client->recv(1.0);

                    if ($this->isClosed()) {
                        return;
                    }

                    if ($client->isDraining() || ! $client->isConnected()) {
                        $this->retiring = true;
                    }

                    if ($response !== null) {
                        $this->handleResponse($response);
                    }

                    if ($this->isClosed()) {
                        return;
                    }

                    $this->auditStreams($client, $response, $writeEpoch);
                } catch (Throwable $throwable) {
                    if ($this->isClosed()) {
                        if (FrameworkCoroutine::causedByCancellation($throwable)) {
                            FailureReporter::report($throwable);
                        }

                        return;
                    }

                    if (FrameworkCoroutine::causedByCancellation($throwable)) {
                        $this->failConnection($this->connectionException(
                            new ForeignCancellationException($throwable->getMessage(), previous: $throwable),
                            'The gRPC response receiver was canceled.',
                        ));

                        return;
                    }

                    $this->failConnection(
                        $this->connectionException(
                            $throwable,
                            'The gRPC response receiver failed.',
                        ),
                        preferDisconnectFailure: true,
                    );

                    return;
                }

                if ($this->closeRetiredConnectionIfIdle()) {
                    return;
                }

                if (
                    $this->pendingState === null
                    && $this->activeStates === []
                    && $this->abandonedStreamIds === []
                ) {
                    return;
                }
            }
        } catch (Throwable $throwable) {
            // This raw receiver is the terminal owner: cancellation ends it, and a cleanup failure,
            // such as a native close failure carrying cancellation, is reported.
            FailureReporter::report($throwable);
        } finally {
            // This is the authoritative signal that the connection no longer owns a receiver.
            $this->receiverCoroutineId = null;
            $this->receiving = false;
        }
    }

    /**
     * Route one response event to its active or pending state.
     */
    private function handleResponse(ResponseInterface $response): void
    {
        $streamId = $response->getStreamId();
        $state = $this->activeStates[$streamId] ?? null;

        if ($state === null && isset($this->abandonedStreamIds[$streamId])) {
            if ($response->isEndStream()) {
                unset($this->abandonedStreamIds[$streamId]);
            }

            return;
        }

        if ($state === null) {
            $state = $this->pendingState;

            if ($state === null || $state->streamId() !== null) {
                throw new ConnectionException(
                    $this->endpoint->peer,
                    "The peer returned an unsolicited HTTP/2 stream [{$streamId}].",
                );
            }

            $this->attachState($state, $streamId);

            if ($state->isAbandoned()) {
                if ($response->isEndStream()) {
                    unset($this->abandonedStreamIds[$streamId]);
                }

                return;
            }
        }

        $isEndStream = $response->isEndStream();

        if ($isEndStream) {
            // Inspect the native stream before detaching so a throwing check still fails this call.
            $nativeStreamOpen = $this->client?->isStreamOpen($streamId) === true;
            unset($this->activeStates[$streamId], $this->abandonedStreamIds[$streamId]);

            // Swoole retains the native stream when a response ends before the request half closes.
            if ($nativeStreamOpen) {
                $this->retiring = true;
            }
        }

        try {
            $state->handle($response);
        } catch (ProtocolException $exception) {
            $state->fail($exception, abandon: ! $isEndStream);
        } catch (Throwable $throwable) {
            if ($isEndStream && ! $this->isClosed() && ! $state->isComplete()) {
                $this->activeStates[$streamId] = $state;
            }

            throw $throwable;
        }
    }

    /**
     * Expire deadlines and detect native streams removed without a response event.
     */
    private function auditStreams(
        ClientInterface $client,
        ?ResponseInterface $response,
        int $writeEpoch,
    ): void {
        $activeStates = $this->activeStates;

        foreach ($activeStates as $streamId => $state) {
            if ($this->closed) {
                return;
            }

            if (($this->activeStates[$streamId] ?? null) !== $state) {
                continue;
            }

            if ($state->expireIfNeeded()) {
                if ($this->isClosed()) {
                    return;
                }

                continue;
            }

            if (
                $this->canAuditMissingStreams($response, $writeEpoch)
                && ! $client->isStreamOpen($streamId)
            ) {
                unset($this->activeStates[$streamId]);
                $state->fail(new ConnectionException(
                    $this->endpoint->peer,
                    "The peer closed HTTP/2 stream [{$streamId}].",
                ));

                if ($this->isClosed()) {
                    return;
                }
            }
        }

        foreach (array_keys($this->abandonedStreamIds) as $streamId) {
            if (
                $this->closed
                || ! $this->canAuditMissingStreams($response, $writeEpoch)
            ) {
                return;
            }

            if (! $client->isStreamOpen($streamId)) {
                unset($this->abandonedStreamIds[$streamId]);
            }
        }
    }

    /**
     * Determine whether an idle poll proved no queued responses remain in Swoole.
     */
    private function canAuditMissingStreams(?ResponseInterface $response, int $writeEpoch): bool
    {
        // @TODO: Closed streams can still have queued responses. Remove the quiet-poll check and write tracking once the minimum Swoole version exposes pending responses.
        return $response === null
            && ! $this->nativeWriteInFlight
            && $this->nativeWriteEpoch === $writeEpoch;
    }

    /**
     * Mark a locally terminal stream for connection retirement.
     */
    private function abandonState(StreamState $state): void
    {
        $streamId = $state->streamId();

        if ($streamId !== null && ($this->activeStates[$streamId] ?? null) === $state) {
            unset($this->activeStates[$streamId]);
            $this->abandonedStreamIds[$streamId] = true;
        }

        $this->retiring = true;
    }

    /**
     * Close a retiring connection once no healthy accepted stream remains.
     */
    private function closeRetiredConnectionIfIdle(): bool
    {
        if (
            ! $this->retiring
            || $this->closed
            || $this->pendingState !== null
            || $this->activeStates !== []
        ) {
            return false;
        }

        if (! $this->acquireSendSemaphore()) {
            return $this->closed;
        }

        $this->releaseSendSemaphore();

        return $this->closed;
    }

    /**
     * Close an idle retired connection while holding the send semaphore.
     */
    private function closeRetiredWhileLocked(?ConnectionException $failure = null): void
    {
        $this->closedAfterRetirement = true;
        $this->terminateWhileLocked($failure ?? new ConnectionException(
            $this->endpoint->peer,
            'The retired gRPC connection was closed.',
        ));
    }

    /**
     * Fail the whole connection from outside the serialized send section.
     */
    private function failConnection(
        ConnectionException $failure,
        bool $preferDisconnectFailure = false,
    ): void {
        if (! $this->acquireSendSemaphore()) {
            return;
        }

        try {
            if (! $this->closed) {
                $this->terminateWhileLocked(
                    $preferDisconnectFailure ? ($this->disconnectFailure ?? $failure) : $failure,
                );
            }
        } finally {
            $this->releaseSendSemaphore();
        }
    }

    /**
     * Terminate native state while the send semaphore is held.
     */
    private function terminateWhileLocked(
        ConnectionException $failure,
        bool $rethrowCloseFailure = false,
    ): void {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->retiring = true;
        $client = $this->client;
        $pendingState = $this->pendingState;
        $activeStates = $this->activeStates;
        $this->client = null;
        $this->pendingState = null;
        $this->activeStates = [];
        $this->abandonedStreamIds = [];
        $this->disconnectFailure = null;

        // Publish closed ownership and settle states before waking queued send waiters.
        $pendingState?->fail($failure);

        foreach ($activeStates as $state) {
            $state->fail($failure);
        }

        $sendWaiters = $this->sendWaiters;
        $this->sendWaiters = [];

        foreach ($sendWaiters as $waiter) {
            $waiter->close();
        }

        // cancelById() can clear the ownership property before yielding deferred cleanup
        // finishes. The captured ID remains required to join the still-live receiver.
        $receiverCoroutineId = $this->receiverCoroutineId;
        $terminalFailure = null;

        if ($receiverCoroutineId !== null && $receiverCoroutineId !== Coroutine::id()) {
            try {
                Coroutine::cancelById($receiverCoroutineId);

                // Native close must wait for physical receiver and engine-client cleanup.
                // A bounded join could still leave the socket owned when its timeout elapsed.
                FrameworkCoroutine::joinUninterruptibly([$receiverCoroutineId]);
            } catch (CanceledException $exception) {
                $terminalFailure = $exception;
            }
        }

        if ($client !== null) {
            try {
                if ($client->isConnected()) {
                    $client->close();
                }
            } catch (Throwable $throwable) {
                if (FrameworkCoroutine::causedByCancellation($throwable)) {
                    $terminalFailure = FailureReporter::preferCancellation($terminalFailure, $throwable);
                } elseif ($rethrowCloseFailure && $terminalFailure === null) {
                    $terminalFailure = new ConnectionException(
                        $this->endpoint->peer,
                        $failure->getMessage() . ' The HTTP/2 client also failed to close: '
                            . ($throwable->getMessage() ?: 'unknown transport failure'),
                        // @phpstan-ignore argument.type (transport failures carry integer codes)
                        $throwable->getCode() !== 0 ? $throwable->getCode() : null,
                        $throwable,
                    );
                } else {
                    FailureReporter::report($throwable);
                }
            }
        }

        try {
            $this->notifyRetired();
        } catch (Throwable $throwable) {
            $terminalFailure = FailureReporter::preferCancellation($terminalFailure, $throwable);
        }

        if ($terminalFailure !== null) {
            throw $terminalFailure;
        }
    }

    /**
     * Terminate uncertain native state while preserving caller cancellation.
     */
    private function terminateAfterCancellation(
        Throwable $cancellation,
        string $fallback,
    ): never {
        try {
            $this->terminateWhileLocked($this->connectionException(
                new ForeignCancellationException($cancellation->getMessage(), previous: $cancellation),
                $fallback,
            ));
        } catch (Throwable $throwable) {
            // The caller's original cancellation remains the primary outcome.
            FailureReporter::report($throwable);
        }

        throw $cancellation;
    }

    /**
     * Surface a settled transport failure or stream completion before fallback write errors.
     */
    private function throwSettledWriteOutcome(StreamState $state): void
    {
        if (($failure = $state->finalFailure()) !== null) {
            throw $failure;
        }

        if ($state->finalStatus() !== null) {
            throw new LogicException('The gRPC call no longer owns an active HTTP/2 stream.');
        }
    }

    /**
     * Acquire exclusive access to connection writes and terminal state.
     *
     * @phpstan-impure
     */
    private function acquireSendSemaphore(?Deadline $deadline = null, ?StreamState $state = null): bool
    {
        if (
            $this->closed
            || $state?->isAbandoned() === true
            || $deadline?->expired() === true
        ) {
            return false;
        }

        if (! $this->sendLocked) {
            $this->sendLocked = true;

            return true;
        }

        /** @var Channel<true> $waiter */
        $waiter = new Channel(1);
        $waiterId = spl_object_id($waiter);
        $this->sendWaiters[$waiterId] = $waiter;
        $state?->onAbandon(static function () use ($waiter): void {
            $waiter->close();
        });

        try {
            while (true) {
                $remainingSeconds = $deadline?->remainingSeconds();

                if ($remainingSeconds === 0.0) {
                    return false;
                }

                if ($waiter->pop($remainingSeconds ?? -1) === true) {
                    return true;
                }

                if ($waiter->wasCanceled()) {
                    throw new CanceledException('Waiting for exclusive gRPC connection access was canceled.');
                }

                if ($waiter->isClosed() || $state?->isAbandoned() === true || $deadline === null || $deadline->expired()) {
                    return false;
                }
            }
        } finally {
            $state?->onAbandon(null);
            unset($this->sendWaiters[$waiterId]);
        }
    }

    /**
     * Close any idle retired connection and release exclusive connection access.
     */
    private function releaseSendSemaphore(?Throwable $thrown = null): void
    {
        try {
            if (
                $this->retiring
                && ! $this->closed
                && $this->pendingState === null
                && $this->activeStates === []
            ) {
                try {
                    $this->closeRetiredWhileLocked();
                } catch (Throwable $cleanupFailure) {
                    if ($thrown === null || FrameworkCoroutine::preferCancellation($thrown, $cleanupFailure) !== $thrown) {
                        throw $cleanupFailure;
                    }

                    FailureReporter::report($cleanupFailure);
                }
            }
        } finally {
            if ($this->sendWaiters === []) {
                $this->sendLocked = false;
            } else {
                $waiter = current($this->sendWaiters);
                assert($waiter instanceof Channel);
                next($this->sendWaiters);
                // Swoole resumes the waiting consumer synchronously, so its finally unsets its
                // entry and may already have handed off or released the lock before push() returns.
                $waiter->push(true);
            }
        }
    }

    /**
     * Notify the owning client that a retiring connection has terminated.
     */
    private function notifyRetired(): void
    {
        if ($this->retirementNotified || ! $this->retiring || $this->onRetired === null) {
            return;
        }

        $this->retirementNotified = true;
        ($this->onRetired)($this);
        $this->onRetired = null;
    }

    /**
     * Normalize a lower transport failure for this endpoint.
     */
    private function connectionException(Throwable $throwable, string $fallback): ConnectionException
    {
        if ($throwable instanceof ConnectionException) {
            return $throwable;
        }

        return new ConnectionException(
            $this->endpoint->peer,
            $throwable->getMessage() ?: $fallback,
            // @phpstan-ignore argument.type (transport failures carry integer codes)
            $throwable->getCode() !== 0 ? $throwable->getCode() : null,
            $throwable,
        );
    }

    /**
     * Return the native write timeout bounded by the current call deadline.
     */
    private function operationTimeout(Deadline $deadline): float
    {
        $remainingSeconds = $deadline->remainingSeconds();

        if ($remainingSeconds === 0.0) {
            throw $this->deadlineException();
        }

        return $remainingSeconds === null
            ? $this->writeTimeout
            : min($this->writeTimeout, $remainingSeconds);
    }

    /**
     * Create the local deadline status.
     */
    private function deadlineStatus(): Status
    {
        return new Status(
            StatusCode::DeadlineExceeded,
            'The gRPC deadline was exceeded.',
        );
    }

    /**
     * Create the local deadline exception.
     */
    private function deadlineException(): RpcException
    {
        return new RpcException(
            StatusCode::DeadlineExceeded,
            'The gRPC deadline was exceeded.',
        );
    }

    /**
     * Create the terminal connection-state exception.
     */
    private function closedException(): ConnectionException
    {
        return new ConnectionException(
            $this->endpoint->peer,
            'The gRPC connection is closed and cannot accept more work.',
        );
    }
}
