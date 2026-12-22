<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Tunnel;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Tunnel\LocalForward;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;

use function feof;
use function fread;
use function Hypervel\Coroutine\run;
use function is_resource;
use function restore_error_handler;
use function set_error_handler;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_pair;

class LocalForwardCreateFailureTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[RunInSeparateProcess]
    public function testAcceptLoopCreationFailureClosesTheListenerAndRestoresState(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);
        run(function (): void {
            $forward = $this->forward();

            try {
                $forward->start();
                $this->fail('Expected coroutine creation to fail.');
            } catch (CoroutineCreateException) {
                $this->assertFalse($forward->running());
                $this->assertFalse($forward->listenerOpen());
            }
        });
    }

    public function testCanceledStartupClosesTheListener(): void
    {
        run(function (): void {
            $forward = $this->forward();
            Coroutine::afterCreated(static fn () => throw new CanceledException);

            try {
                $forward->start();
                $this->assertFalse($forward->running());
                $this->assertFalse($forward->listenerOpen());
            } finally {
                $forward->stop();
            }
        });
    }

    public function testFailedAcceptYieldsAndCannotTakeOverARestartedListener(): void
    {
        run(function (): void {
            $forward = $this->forward();
            [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $attempts = 0;

            // A connected socket fails accept immediately. Bound retries if the loop stops yielding.
            set_error_handler(static function () use (&$attempts): bool {
                if (++$attempts > 1) {
                    throw new RuntimeException('Retried accept before yielding.');
                }

                return true;
            });

            try {
                $listener = Coroutine::create(static fn () => $forward->listenOn($socket));
                $this->assertSame(1, $attempts);
                $forward->stop();
                $forward->start();
                Coroutine::join([$listener], 1);
                $this->assertFalse(Coroutine::exists($listener));
                $this->assertSame(1, $attempts);
                $this->assertTrue($forward->listenerOpen());
            } finally {
                restore_error_handler();
                $forward->stop();
                fclose($peer);
            }
        });
    }

    #[RunInSeparateProcess]
    public function testClientHandlerCreationFailureClosesTheClientAndKeepsAccepting(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 2]);
        run(function (): void {
            $forward = $this->forward()->start();

            try {
                $this->assertPeerCloses($forward->address());
                $this->assertPeerCloses($forward->address());
                $this->assertTrue($forward->running());
                $this->assertTrue($forward->listenerOpen());
            } finally {
                $forward->stop();
            }
        });
    }

    /**
     * Assert stop drains an accept loop that is blocked without a client.
     */
    #[RunInSeparateProcess]
    public function testStopDrainsBlockedAcceptBeforeReturning(): void
    {
        $coroutinesWhileBlocked = null;
        $coroutinesAfterStop = null;
        $runningAfterStop = null;
        $listenerOpenAfterStop = null;

        run(function () use (
            &$coroutinesWhileBlocked,
            &$coroutinesAfterStop,
            &$runningAfterStop,
            &$listenerOpenAfterStop,
        ): void {
            $forward = $this->forward()->start();
            $coroutinesWhileBlocked = SwooleCoroutine::stats()['coroutine_num'];

            $forward->stop();

            $coroutinesAfterStop = SwooleCoroutine::stats()['coroutine_num'];
            $runningAfterStop = $forward->running();
            $listenerOpenAfterStop = $forward->listenerOpen();
        });

        $this->assertSame(2, $coroutinesWhileBlocked);
        $this->assertSame(1, $coroutinesAfterStop);
        $this->assertFalse($runningAfterStop);
        $this->assertFalse($listenerOpenAfterStop);
    }

    /**
     * Assert stop drains accepted client handlers before returning.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testStopDrainsActiveClientHandlersBeforeReturning(bool $interrupt): void
    {
        $returnedBeforeCleanup = null;
        $finishedCleanup = null;
        $extraCoroutines = null;
        run(function () use ($interrupt, &$returnedBeforeCleanup, &$finishedCleanup, &$extraCoroutines): void {
            $handlerStarted = new Channel(1);
            $cleanupStarted = new Channel(1);
            $finishCleanup = new Channel(1);
            $stopCompleted = new Channel(1);
            $forward = new LocalForwardDrainTestForward(
                new PendingConnection(new LocalForwardCreateFailureTestManager, 'node.internal'),
                $handlerStarted,
                $cleanupStarted,
                $finishCleanup,
            );
            $baselineCoroutines = SwooleCoroutine::stats()['coroutine_num'];
            $client = null;
            $stopCoroutineId = null;
            $cleanupReleased = false;

            try {
                $forward->start();
                $client = stream_socket_client("tcp://{$forward->address()}", $errorCode, $errorMessage, 1);

                $this->assertIsResource($client, $errorMessage);
                $this->assertTrue($handlerStarted->pop(1));

                $stopCoroutineId = Coroutine::create(function () use ($forward, $stopCompleted): void {
                    try {
                        $forward->stop();
                        $stopCompleted->push(true);
                    } catch (CanceledException $exception) {
                        $stopCompleted->push($exception);
                    }
                });

                $this->assertTrue($cleanupStarted->pop(1));
                if ($interrupt) {
                    SwooleCoroutine::cancel($stopCoroutineId, true);
                }
                $returnedBeforeCleanup = ! $stopCompleted->isEmpty();

                $finishCleanup->push(true);
                $cleanupReleased = true;

                $outcome = $stopCompleted->pop(1);
                if ($interrupt) {
                    $this->assertInstanceOf(CanceledException::class, $outcome);
                } else {
                    $this->assertTrue($outcome);
                }
            } finally {
                if (! $cleanupReleased) {
                    $finishCleanup->push(true);
                }

                if ($stopCoroutineId === null) {
                    $forward->stop();
                } else {
                    Coroutine::join([$stopCoroutineId]);
                }

                if (is_resource($client)) {
                    fclose($client);
                }
            }

            $finishedCleanup = $forward->cleanupCompleted;
            $extraCoroutines = SwooleCoroutine::stats()['coroutine_num'] - $baselineCoroutines;
        });

        $this->assertFalse($returnedBeforeCleanup);
        $this->assertTrue($finishedCleanup);
        $this->assertSame(0, $extraCoroutines);
    }

    /**
     * Assert stop drains coroutine-level handler cleanup before returning.
     */
    public function testStopDrainsDeferredClientHandlerCleanupBeforeReturning(): void
    {
        run(function (): void {
            $handlerStarted = new Channel(1);
            $deferredCleanupStarted = new Channel(1);
            $finishDeferredCleanup = new Channel(1);
            $stopCompleted = new Channel(1);
            $forward = new LocalForwardDeferredDrainTestForward(
                new PendingConnection(new LocalForwardCreateFailureTestManager, 'node.internal'),
                $handlerStarted,
                $deferredCleanupStarted,
                $finishDeferredCleanup,
            );
            $baselineCoroutines = SwooleCoroutine::stats()['coroutine_num'];
            $client = null;
            $stopCoroutineId = null;
            $cleanupReleased = false;

            try {
                $forward->start();
                $client = stream_socket_client("tcp://{$forward->address()}", $errorCode, $errorMessage, 1);

                $this->assertIsResource($client, $errorMessage);
                $this->assertTrue($handlerStarted->pop(1));

                $stopCoroutineId = Coroutine::create(function () use ($forward, $stopCompleted): void {
                    $forward->stop();
                    $stopCompleted->push(true);
                });

                $this->assertTrue($deferredCleanupStarted->pop(1));
                $this->assertFalse($stopCompleted->pop(0.001));

                try {
                    $forward->stop();
                    $this->fail('The second stop returned while a client handler was still running.');
                } catch (SshException $exception) {
                    $this->assertSame('Could not join the SSH local forward client handlers: Swoole error ' . SWOOLE_ERROR_WRONG_OPERATION . '.', $exception->getMessage());
                    $this->assertFalse($forward->deferredCleanupCompleted);
                }

                $finishDeferredCleanup->push(true);
                $cleanupReleased = true;

                $this->assertTrue($stopCompleted->pop(1));
            } finally {
                if (! $cleanupReleased) {
                    $finishDeferredCleanup->push(true);
                }

                if ($stopCoroutineId === null) {
                    $forward->stop();
                } else {
                    Coroutine::join([$stopCoroutineId]);
                }

                if (is_resource($client)) {
                    fclose($client);
                }
            }

            $this->assertTrue($forward->deferredCleanupCompleted);
            $this->assertSame($baselineCoroutines, SwooleCoroutine::stats()['coroutine_num']);
        });
    }

    /**
     * Assert a bridge failure remains primary while every client resource is released.
     */
    public function testClientCleanupPreservesBridgeFailureAndReleasesEveryOwner(): void
    {
        $bridgeFailure = new RuntimeException('bridge failed');
        $releaseCount = 0;
        $tunnel = new Tunnel(
            fopen('php://temp', 'r+'),
            '127.0.0.1',
            22,
            fn () => throw new RuntimeException('tunnel close failed'),
        );
        $session = new Session(
            new LocalForwardCleanupConnection($tunnel),
            new OperationContext('operation-1', null, 60, 30),
            function () use (&$releaseCount): void {
                ++$releaseCount;
            },
        );
        $forward = new LocalForwardCleanupTestForward(
            new LocalForwardCleanupPendingConnection($session),
            $bridgeFailure,
        );
        $client = fopen('php://temp', 'r+');

        try {
            $forward->handle($client);
            $this->fail('Expected the local-forward bridge to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($bridgeFailure, $exception);
        }

        $this->assertSame(1, $releaseCount);
        $this->assertFalse(is_resource($client));
    }

    /**
     * Assert the first cleanup failure wins while later cleanup still runs.
     */
    public function testClientCleanupPreservesFirstCleanupFailureAndReleasesLaterOwners(): void
    {
        $tunnelFailure = new RuntimeException('tunnel close failed');
        $releaseCount = 0;
        $tunnel = new Tunnel(
            fopen('php://temp', 'r+'),
            '127.0.0.1',
            22,
            fn () => throw $tunnelFailure,
        );
        $session = new Session(
            new LocalForwardCleanupConnection($tunnel),
            new OperationContext('operation-1', null, 60, 30),
            function () use (&$releaseCount): void {
                ++$releaseCount;

                throw new RuntimeException('session release failed');
            },
        );
        $forward = new LocalForwardCleanupTestForward(
            new LocalForwardCleanupPendingConnection($session),
        );
        $client = fopen('php://temp', 'r+');

        try {
            $forward->handle($client);
            $this->fail('Expected local-forward cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($tunnelFailure, $exception);
        }

        $this->assertSame(1, $releaseCount);
        $this->assertFalse(is_resource($client));
    }

    /**
     * Create a local-forward test double.
     */
    protected function forward(): LocalForwardCreateFailureTestForward
    {
        $manager = new LocalForwardCreateFailureTestManager;

        return new LocalForwardCreateFailureTestForward(
            new PendingConnection($manager, 'node.internal'),
            '127.0.0.1',
            0,
            '127.0.0.1',
            22,
        );
    }

    /**
     * Assert the listener closes a client whose handler could not start.
     */
    protected function assertPeerCloses(string $address): void
    {
        $client = stream_socket_client("tcp://{$address}", $errorCode, $errorMessage, 1);

        $this->assertIsResource($client, $errorMessage);
        stream_set_timeout($client, 1);
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
        fclose($client);
    }
}

class LocalForwardCreateFailureTestForward extends LocalForward
{
    /**
     * Run the accept loop on a supplied socket.
     *
     * @param resource $socket
     */
    public function listenOn(mixed $socket): void
    {
        $this->server = $socket;
        $this->running = true;
        $this->acceptLoop($socket);
    }

    /**
     * Determine whether the forward is running.
     */
    public function running(): bool
    {
        return $this->running;
    }

    /**
     * Determine whether the listener is open.
     */
    public function listenerOpen(): bool
    {
        return is_resource($this->server);
    }
}

class LocalForwardCreateFailureTestManager extends SshManager
{
    public function __construct()
    {
    }

    /**
     * Get the default SSH port.
     */
    public function defaultPort(): int
    {
        return 22;
    }
}

class LocalForwardCleanupPendingConnection extends PendingConnection
{
    public function __construct(
        protected Session $session,
    ) {
    }

    /**
     * Return the configured test Session.
     */
    public function connect(): Session
    {
        return $this->session;
    }
}

class LocalForwardCleanupConnection extends Connection
{
    public function __construct(
        protected Tunnel $tunnel,
    ) {
    }

    /**
     * Return the configured test tunnel.
     */
    public function tunnel(OperationContext $context, string $host, int $port): Tunnel
    {
        return $this->tunnel;
    }
}

class LocalForwardCleanupTestForward extends LocalForward
{
    public function __construct(PendingConnection $connection, protected ?RuntimeException $bridgeFailure = null)
    {
        parent::__construct($connection, '127.0.0.1', 0, '127.0.0.1', 22);
    }

    /**
     * Handle one test client.
     *
     * @param resource $client
     */
    public function handle(mixed $client): void
    {
        $this->handleClient($client);
    }

    /**
     * Complete or fail the test bridge.
     */
    protected function bridge(mixed $left, mixed $right): void
    {
        if ($this->bridgeFailure !== null) {
            throw $this->bridgeFailure;
        }
    }
}

class LocalForwardDrainTestForward extends LocalForward
{
    public bool $cleanupCompleted = false;

    public function __construct(
        PendingConnection $connection,
        protected Channel $handlerStarted,
        protected Channel $cleanupStarted,
        protected Channel $finishCleanup,
    ) {
        parent::__construct($connection, '127.0.0.1', 0, '127.0.0.1', 22);
    }

    /**
     * Hold one accepted client in its cleanup phase.
     *
     * @param resource $client
     */
    protected function handleClient(mixed $client): void
    {
        $this->handlerStarted->push(true);

        while ($this->running) {
            Coroutine::sleep(0.001);
        }

        $this->cleanupStarted->push(true);
        $this->finishCleanup->pop();
        $this->cleanupCompleted = true;
        fclose($client);
    }
}

class LocalForwardDeferredDrainTestForward extends LocalForward
{
    public bool $deferredCleanupCompleted = false;

    public function __construct(
        PendingConnection $connection,
        protected Channel $handlerStarted,
        protected Channel $deferredCleanupStarted,
        protected Channel $finishDeferredCleanup,
    ) {
        parent::__construct($connection, '127.0.0.1', 0, '127.0.0.1', 22);
    }

    /**
     * Complete one accepted client before a yielding coroutine defer.
     *
     * @param resource $client
     */
    protected function handleClient(mixed $client): void
    {
        Coroutine::defer(function () use ($client): void {
            $this->deferredCleanupStarted->push(true);
            $this->finishDeferredCleanup->pop();
            $this->deferredCleanupCompleted = true;
            fclose($client);
        });
        $this->handlerStarted->push(true);

        while ($this->running) {
            Coroutine::sleep(0.001);
        }
    }
}
