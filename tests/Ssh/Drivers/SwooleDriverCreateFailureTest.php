<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Drivers;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Ssh\Connectors\ConnectedSession;
use Hypervel\Ssh\Connectors\Connector;
use Hypervel\Ssh\Doctor;
use Hypervel\Ssh\Drivers\SwooleDriver;
use Hypervel\Ssh\Exceptions\SshExtensionMissingException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_diff_key;
use function array_keys;
use function fread;
use function fwrite;
use function get_resources;
use function Hypervel\Coroutine\run;
use function is_resource;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_pair;

class SwooleDriverCreateFailureTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    /**
     * Assert native readiness is checked before physical connection setup.
     */
    public function testConnectRejectsAnUnsupportedRuntimeBeforeOpeningAConnection(): void
    {
        $failure = new SshExtensionMissingException('unsupported runtime');
        $doctor = new class($failure) extends Doctor {
            public function __construct(protected SshExtensionMissingException $failure)
            {
            }

            public function assertReady(): void
            {
                throw $this->failure;
            }
        };
        $driver = new SwooleDriverReadinessHarness($doctor);

        try {
            $driver->connect(
                Double::for(PendingConnection::class)->strict(),
                new OperationContext('operation-1', null, 60, 30),
            );
            $this->fail('Expected the unsupported runtime to be rejected.');
        } catch (SshExtensionMissingException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testConnectPreservesCancellationFromFailureCleanup(bool $canceled): void
    {
        $failure = new RuntimeException('Host verification failed.');
        $cleanup = new RuntimeException('Connector cleanup failed.', previous: $canceled ? new CanceledException('Canceled.') : null);
        $doctor = Double::for(Doctor::class)->strict();
        $doctor->expects('assertReady');
        $deadline = Double::for(Deadline::class)->strict();
        $deadline->expects('run')->resolves(static fn (callable $callback) => $callback());
        $connector = Double::for(Connector::class)->strict();
        $connector->expects('connect')->returns(new ConnectedSession(null, [static fn () => throw $cleanup]));
        $driver = Double::for(new SwooleDriver($doctor, new Repository(['ssh' => ['defaults' => ['connect_timeout' => 1.0]]]), $deadline))->passthru();
        $driver->expects('connectorFor')->returns($connector);
        $driver->expects('verifyHostKey')->throws($failure);
        $pending = Double::for(PendingConnection::class)->strict();
        $pending->expects('getConnectTimeout')->returns(null);

        try {
            $driver->connect($pending, new OperationContext('operation', null, 60, 30));
            $this->fail('Connection verification must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $cleanup : $failure, $exception);
        }
    }

    public function testBridgeClosesItsListenerAfterAcceptingOneClient(): void
    {
        $received = '';
        $acceptedSecondClient = false;
        run(function () use (&$received, &$acceptedSecondClient): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $this->assertIsArray($pair);
            [$channel, $peer] = $pair;
            $tunnel = new Tunnel($channel, '127.0.0.1', 22);
            $cleanup = $client = $secondClient = null;

            try {
                [$host, $port, $cleanup] = (new SwooleDriverCreateFailureTestHarness)->bridgeTunnel($tunnel);
                $address = "tcp://{$host}:{$port}";
                $client = stream_socket_client($address, timeout: 2);
                $this->assertIsResource($client);
                stream_set_timeout($client, 2);

                fwrite($peer, 'a');
                $received .= fread($client, 1);
                $secondClient = @stream_socket_client($address, timeout: 2);
                $acceptedSecondClient = is_resource($secondClient);
                fwrite($peer, 'b');
                $received .= fread($client, 1);
            } finally {
                if ($cleanup !== null) {
                    $cleanup();
                }
                foreach ([$client, $secondClient] as $stream) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $tunnel->close();
                fclose($peer);
            }
        });

        $this->assertSame('ab', $received);
        $this->assertFalse($acceptedSecondClient);
    }

    #[TestWith([true], 'child canceled')]
    #[TestWith([false], 'connector closed')]
    public function testBridgeReleasesItsListenerWhenInterruptedDuringStartup(bool $cancelChild): void
    {
        $failure = new RuntimeException('startup hook failed');
        $reported = [];
        $openStreams = null;
        $childRunning = null;

        run(function () use ($cancelChild, $failure, &$reported, &$openStreams, &$childRunning): void {
            $resume = new Channel(1);
            $handler = Double::for(ExceptionHandler::class)->strict();
            $handler->allows('report')->resolves(static function (Throwable $exception) use ($failure, $resume, &$reported, &$child): void {
                $reported[] = $exception;
                if ($exception === $failure) {
                    $child = Coroutine::id();
                    $resume->pop(1);
                }
            });
            Container::getInstance()->instance(ExceptionHandler::class, $handler);
            Coroutine::afterCreated(static fn () => throw $failure);

            $driver = new SwooleDriverCreateFailureTestHarness;
            $tunnel = new Tunnel(fopen('php://temp', 'r+'), '127.0.0.1', 22);
            $streamsBefore = get_resources('stream');
            $cleanup = null;

            try {
                [, , $cleanup] = $driver->bridgeTunnel($tunnel);
                if ($cancelChild) {
                    EngineCoroutine::cancelById($child, throwException: true);
                } else {
                    $cleanup();
                    $tunnel->close();
                    $resume->close();
                }

                Coroutine::join([$child], 1);
                $childRunning = Coroutine::exists($child);
                $openStreams = array_diff_key(get_resources('stream'), $streamsBefore);
            } finally {
                if ($cleanup !== null) {
                    $cleanup();
                }
                $tunnel->close();
            }
        });

        $this->assertFalse($childRunning);
        $this->assertSame([$failure], $reported);
        $this->assertSame([], $openStreams);
    }

    #[RunInSeparateProcess]
    public function testBridgeCreationFailureClosesTheLoopbackListener(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);
        SwooleCoroutine\run(function (): void {
            $driver = new SwooleDriverCreateFailureTestHarness;
            $tunnel = new Tunnel(fopen('php://temp', 'r+'), '127.0.0.1', 22);
            $streamsBefore = get_resources('stream');

            try {
                $driver->bridgeTunnel($tunnel);
                $this->fail('Expected coroutine creation to fail.');
            } catch (CoroutineCreateException) {
                $this->assertSame(array_keys($streamsBefore), array_keys(get_resources('stream')));
            } finally {
                $tunnel->close();
            }
        });
    }

    /**
     * Assert failed pre-return cleanup still runs every connector callback.
     */
    public function testConnectedSessionCleanupRunsEveryCallbackAndPreservesTheFirstFailure(): void
    {
        $failure = new RuntimeException('first callback failed');
        $order = [];
        $connectedSession = new ConnectedSession(null, [
            function () use (&$order): void {
                $order[] = 'later cleanup';
            },
            function () use (&$order, $failure): void {
                $order[] = 'first failure';

                throw $failure;
            },
        ]);

        try {
            (new SwooleDriverCreateFailureTestHarness)->cleanup($connectedSession);
            $this->fail('Expected connected-session cleanup to report the first callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(['first failure', 'later cleanup'], $order);
    }
}

class SwooleDriverReadinessHarness extends SwooleDriver
{
    public function __construct(Doctor $doctor)
    {
        $this->doctor = $doctor;
    }
}

class SwooleDriverCreateFailureTestHarness extends SwooleDriver
{
    public function __construct()
    {
    }

    /**
     * Bridge a test tunnel to a loopback listener.
     */
    public function bridgeTunnel(Tunnel $tunnel): array
    {
        return $this->bridgeTunnelToLocal($tunnel);
    }

    /**
     * Clean up a test connected session.
     */
    public function cleanup(ConnectedSession $connectedSession): void
    {
        $this->cleanupConnectedSession($connectedSession);
    }
}
