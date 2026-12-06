<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Closure;
use Hypervel\ConnectionPool\Events\ConnectionReleasing;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Pool\DatabasePool;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Engine\Channel;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Events\TunnelOpened;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Tunnel\LocalForward;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\CanceledException;

use function fwrite;
use function is_resource;
use function rewind;
use function str_repeat;
use function stream_socket_client;
use function stream_socket_pair;
use function stream_wrapper_unregister;
use function strlen;
use function usleep;

#[WithConfig('ssh.governance.per_target_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_concurrency', 0)]
class DatabaseSessionReleaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(stream_wrapper_register(SessionReleaseSftpWrapper::SCHEME, SessionReleaseSftpWrapper::class));
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(SessionReleaseSftpWrapper::SCHEME);

        parent::tearDown();
    }

    /**
     * Configure a pool with a single physical session.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.sessions', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => [
                'testing_enabled' => true,
                'max_connections' => 1,
                'wait_timeout' => 1.0,
                'events' => [ConnectionReleasing::class],
            ],
        ]);
    }

    #[DataProvider('deadlineTimeouts')]
    public function testDeadlineOperationsRunAfterTheCallerReturnsIdleSessions(?float $timeout): void
    {
        DB::connection('sessions')->selectOne('select 1');

        $borrowed = (new Deadline)->run(fn (): int => $this->pool()->getBorrowedCount(), $timeout, 'operation');

        $this->assertSame(0, $borrowed);
    }

    /**
     * Provide an operation run inline and one run in a timed child.
     */
    public static function deadlineTimeouts(): array
    {
        return ['inline' => [null], 'timed' => [1.0]];
    }

    public function testDeadlineIncludesTheTimeTakenToReturnSessions(): void
    {
        DB::connection('sessions')->selectOne('select 1');
        Event::listen(ConnectionReleasing::class, static function (): void {
            usleep(20_000);
        });
        $started = false;

        try {
            (new Deadline)->run(static function () use (&$started): void {
                $started = true;
            }, 0.01, 'operation');
            $this->fail('The deadline must not restart after returning sessions.');
        } catch (TimeoutException $exception) {
            $this->assertSame('The SSH operation timed out after 0.01 seconds.', $exception->getMessage());
        }

        $this->assertFalse($started);
    }

    public function testAsyncOperationWaitsReturnIdleSessionsWhileTheOperationRuns(): void
    {
        $operation = new AsyncOperation('operation-1');
        $borrowed = null;
        $owner = Coroutine::create(function () use ($operation, &$borrowed): void {
            $operation->runInCoroutine(Coroutine::id());
            // Let the caller reach its wait.
            usleep(10_000);
            $borrowed = $this->pool()->getBorrowedCount();
            $operation->succeed(new CommandResult);
        });

        try {
            DB::connection('sessions')->selectOne('select 1');

            $operation->wait();
        } finally {
            Coroutine::join([$owner], 1);
        }

        $this->assertSame(0, $borrowed);
    }

    public function testAsyncOperationWaitsReclaimAFinishedOperationsTeardownWhenReturningSessionsFails(): void
    {
        $operation = new AsyncOperation('operation-1');
        $tearingDown = new Channel(1);
        $finishTeardown = new Channel(1);
        $tornDown = false;
        $owner = Coroutine::create(static function () use ($operation, $tearingDown, $finishTeardown, &$tornDown): void {
            $operation->runInCoroutine(Coroutine::id());
            Coroutine::defer(static function () use ($tearingDown, $finishTeardown, &$tornDown): void {
                $tearingDown->push(true);
                $finishTeardown->pop();
                // The teardown yields at least once, so only a wait that joins it sees it finish.
                usleep(1_000);
                $tornDown = true;
            });
            $operation->succeed(new CommandResult);
        });
        $failure = new CanceledException('Waiting was cancelled.');
        $failing = true;
        Event::listen(ConnectionReleasing::class, static function () use ($finishTeardown, $failure, &$failing): void {
            if ($failing) {
                // The teardown can finish only once the failing wait yields.
                $finishTeardown->close();

                throw $failure;
            }
        });

        try {
            $this->assertTrue($tearingDown->pop(1));
            DB::connection('sessions')->selectOne('select 1');

            try {
                $operation->wait();
                $this->fail('The release failure must escape the wait.');
            } catch (CanceledException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertTrue($tornDown);
        } finally {
            $failing = false;
            $finishTeardown->close();
            Coroutine::join([$owner], 1);
        }
    }

    #[WithConfig('ssh.pools.default.max_connections', 1)]
    public function testPooledCheckoutsReturnIdleSessionsWhileWaitingForAnSshConnection(): void
    {
        $ssh = $this->ssh(new SessionObservingSshConnection($this->pool()));
        $holding = new Channel(1);
        $borrowed = null;
        $holder = Coroutine::create(function () use ($ssh, $holding, &$borrowed): void {
            $session = $ssh->to('node.internal')->pooled()->connect();
            $holding->push(true);
            // Let the caller reach its wait for the pooled connection.
            usleep(10_000);
            $borrowed = $this->pool()->getBorrowedCount();
            $session->disconnect();
        });

        try {
            $this->assertTrue($holding->pop(1));
            DB::connection('sessions')->selectOne('select 1');

            $ssh->to('node.internal')->pooled()->run('uptime');
        } finally {
            Coroutine::join([$holder], 1);
            $ssh->poolManager()->purgeAll();
        }

        $this->assertSame(0, $borrowed);
    }

    public function testFanOutReturnsTheCallersIdleSessionsBeforeWaitingForItsTargets(): void
    {
        $connection = new SessionObservingSshConnection($this->pool());
        DB::connection('sessions')->selectOne('select 1');

        $this->ssh($connection)->pool(['a.internal', 'b.internal'])->run('uptime');

        $this->assertSame([0, 0], $connection->borrowed);
    }

    /**
     * @param Closure(Sftp): mixed $operation
     */
    #[DataProvider('sftpOperations')]
    public function testSftpOperationsReturnIdleSessionsBeforeTheirRemoteCalls(Closure $operation): void
    {
        DB::connection('sessions')->selectOne('select 1');

        // Nothing else in these operations returns sessions, so an empty pool shows the seam released.
        $operation(new SessionReleaseSftp);

        $this->assertSame(0, $this->pool()->getBorrowedCount());
    }

    /**
     * Provide one operation through each SFTP I/O seam.
     */
    public static function sftpOperations(): array
    {
        return [
            'read stream' => [static fn (Sftp $sftp): bool => fclose($sftp->readStream('/file.txt'))],
            'write stream' => [static fn (Sftp $sftp): bool => fclose($sftp->writeStream('/written.txt'))],
            'read contents' => [static fn (Sftp $sftp): string => $sftp->get('/file.txt')],
            'existence check' => [static fn (Sftp $sftp): bool => $sftp->exists('/file.txt')],
            'extension call' => [static fn (Sftp $sftp) => $sftp->delete('/file.txt')],
        ];
    }

    /**
     * @param Closure(ChannelSessionReleaseConnection, OperationContext): object $prepare
     * @param Closure(object, OperationContext): mixed $operation
     */
    #[DataProvider('channelOperations')]
    public function testChannelOperationsReturnIdleSessionsBeforeWaitingOnTheServer(Closure $prepare, Closure $operation): void
    {
        $context = new OperationContext('operation-1', null, 60, 30);
        $subject = $prepare(new ChannelSessionReleaseConnection, $context);
        DB::connection('sessions')->selectOne('select 1');

        // Nothing else in these operations returns sessions, so an empty pool shows the boundary released.
        $operation($subject, $context);

        $this->assertSame(0, $this->pool()->getBorrowedCount());
    }

    /**
     * Provide each terminal, tunnel and SFTP channel boundary.
     */
    public static function channelOperations(): array
    {
        $connection = static fn (ChannelSessionReleaseConnection $connection): ChannelSessionReleaseConnection => $connection;
        $terminal = static fn (ChannelSessionReleaseConnection $connection, OperationContext $context): Terminal => $connection->terminal($context);
        $tunnel = static fn (ChannelSessionReleaseConnection $connection, OperationContext $context): Tunnel => $connection->tunnel($context, 'db.internal', 5432);

        return [
            'terminal open' => [$connection, $terminal],
            'terminal read' => [$terminal, static fn (Terminal $terminal): string => $terminal->read()],
            'terminal write' => [$terminal, static fn (Terminal $terminal): int => $terminal->write('uptime')],
            'terminal close' => [$terminal, static fn (Terminal $terminal) => $terminal->close()],
            'tunnel open' => [$connection, $tunnel],
            'tunnel read' => [$tunnel, static fn (Tunnel $tunnel): string => $tunnel->read()],
            'tunnel write' => [$tunnel, static fn (Tunnel $tunnel): int => $tunnel->write('query')],
            'tunnel close' => [$tunnel, static fn (Tunnel $tunnel) => $tunnel->close()],
            'sftp open' => [$connection, static fn (ChannelSessionReleaseConnection $connection) => $connection->sftp(static fn (): null => null)],
        ];
    }

    public function testCommandOutputCallbacksReturnTheirSessionsBeforeWaitingForMoreOutput(): void
    {
        [$stdout, $stdoutPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        [$stderr, $stderrPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($stdoutPeer, 'output');
        fclose($stderrPeer);
        $writer = Coroutine::create(static function () use ($stdoutPeer): void {
            // Keep the command running until the reader has waited for more output.
            usleep(20_000);
            fclose($stdoutPeer);
        });

        try {
            (new ChannelSessionReleaseConnection)->readStreams($stdout, $stderr, static function (): void {
                DB::connection('sessions')->selectOne('select 1');
            });
        } finally {
            Coroutine::join([$writer], 1);
            fclose($stdout);
            fclose($stderr);
        }

        $this->assertSame(0, $this->pool()->getBorrowedCount());
    }

    public function testAContinuouslyReadableCommandLetsAnotherCoroutineRunBetweenChunks(): void
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        fwrite($stdout, str_repeat('x', 32768));
        rewind($stdout);
        $connection = new ChannelSessionReleaseConnection;
        $siblingRan = false;
        $yieldedDuringOutput = false;
        $sibling = Coroutine::create(static function () use (&$siblingRan): void {
            usleep(1);
            $siblingRan = true;
        });

        try {
            $connection->readStreams($stdout, $stderr, function () use ($connection, &$siblingRan, &$yieldedDuringOutput): void {
                ++$connection->clockOffset;
                $yieldedDuringOutput = $siblingRan;
            });
            $this->assertTrue($yieldedDuringOutput);
        } finally {
            Coroutine::join([$sibling]);
            fclose($stdout);
            fclose($stderr);
        }
    }

    public function testCommandOutputArrivingAfterReturningSessionsOutlastedTheIdleTimeoutTimesOut(): void
    {
        [$stdout, $stdoutPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        [$stderr, $stderrPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($stdoutPeer, 'output');
        fclose($stderrPeer);
        $connection = new ChannelSessionReleaseConnection;
        $slow = true;
        Event::listen(ConnectionReleasing::class, static function () use ($connection, $stdoutPeer, &$slow): void {
            if ($slow) {
                // Releasing outlasts the idle timeout, and the command's last output arrives meanwhile.
                $slow = false;
                $connection->clockOffset += 10;
                fwrite($stdoutPeer, 'late');
                fclose($stdoutPeer);
            }
        });

        try {
            $connection->readStreams($stdout, $stderr, static function (): void {
                DB::connection('sessions')->selectOne('select 1');
            });
            $this->fail('Output arriving after the idle timeout must not restart it.');
        } catch (TimeoutException $exception) {
            $this->assertSame('The SSH command produced no output for 5 seconds.', $exception->getMessage());
        } finally {
            if (is_resource($stdoutPeer)) {
                fclose($stdoutPeer);
            }

            fclose($stdout);
            fclose($stderr);
        }
    }

    public function testLocalForwardBridgesStartWithoutTheTunnelListenersSessions(): void
    {
        Event::listen(TunnelOpened::class, static function (): void {
            DB::connection('sessions')->selectOne('select 1');
        });
        $forward = $this->localForward();
        $client = stream_socket_client('tcp://' . $forward->address());

        try {
            $this->assertTrue($forward->bridging->pop(1));
            $this->assertSame([0], $forward->borrowed);
        } finally {
            $forward->finishBridges->close();
            fclose($client);
            $forward->stop();
        }
    }

    public function testStoppingALocalForwardReturnsIdleSessionsWhileBridgesFinish(): void
    {
        $forward = $this->localForward();
        $client = stream_socket_client('tcp://' . $forward->address());
        $borrowed = null;
        $finisher = null;

        try {
            $this->assertTrue($forward->bridging->pop(1));
            DB::connection('sessions')->selectOne('select 1');
            $finisher = Coroutine::create(function () use ($forward, &$borrowed): void {
                // Let the caller reach its wait for the running bridge.
                usleep(10_000);
                $borrowed = $this->pool()->getBorrowedCount();
                $forward->finishBridges->close();
            });

            $forward->stop();
        } finally {
            $forward->finishBridges->close();
            fclose($client);
            $forward->stop();

            if ($finisher !== null) {
                Coroutine::join([$finisher], 1);
            }
        }

        $this->assertSame(0, $borrowed);
    }

    public function testStoppingALocalForwardFinishesItsBridgesWhenReturningSessionsFails(): void
    {
        $forward = $this->localForward();
        $client = stream_socket_client('tcp://' . $forward->address());
        $failure = new CanceledException('Stopping was cancelled.');
        $failing = true;
        Event::listen(ConnectionReleasing::class, static function () use ($forward, $failure, &$failing): void {
            if ($failing) {
                // The bridge can finish only once the failing stop yields.
                $forward->finishBridges->close();

                throw $failure;
            }
        });

        try {
            $this->assertTrue($forward->bridging->pop(1));
            DB::connection('sessions')->selectOne('select 1');

            try {
                $forward->stop();
                $this->fail('The release failure must escape the stop.');
            } catch (CanceledException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertTrue($forward->finished);
        } finally {
            $failing = false;
            $forward->finishBridges->close();
            fclose($client);
            $forward->stop();
        }
    }

    public function testDirectoryScansReturnIdleSessionsBeforeOpeningTheDirectory(): void
    {
        DB::connection('sessions')->selectOne('select 1');

        try {
            (new SessionReleaseSftp)->files('/directory');
            $this->fail('A PHP directory handle cannot report the end of its listing like the SSH2 wrapper does.');
        } catch (SftpException $exception) {
            // The listing fails at its end-of-listing check, after the directory was opened.
            $this->assertSame('Unable to list remote directory [/directory].', $exception->getMessage());
        }

        $this->assertSame(0, $this->pool()->getBorrowedCount());
    }

    /**
     * Get the single-session pool.
     */
    protected function pool(): DatabasePool
    {
        return $this->app->make(PoolManager::class)->pool('sessions');
    }

    /**
     * Get an SSH manager whose driver connects to the given fake connection.
     */
    protected function ssh(Connection $connection): SshManager
    {
        $manager = $this->app->make(SshManager::class);
        $manager->extend('swoole', static fn (): Driver => new SessionReleaseSshDriver($connection));

        return $manager;
    }

    /**
     * Start a local forward whose bridges are held open by the test.
     */
    protected function localForward(): SessionObservingLocalForward
    {
        $connection = new ChannelSessionReleaseConnection($this->app->make('events'));

        return (new SessionObservingLocalForward($this->ssh($connection)->to('node.internal'), $this->pool()))->start();
    }
}

class ChannelSessionReleaseConnection extends Connection
{
    /**
     * Seconds added to the monotonic clock.
     */
    public float $clockOffset = 0.0;

    /**
     * Create a connection whose SSH2 channels are local streams.
     */
    public function __construct(?Dispatcher $events = null)
    {
        parent::__construct(session: 'session', events: $events);
    }

    /**
     * Read command streams through the real output loop.
     *
     * @param resource $stdout
     * @param resource $stderr
     * @return array{0: string, 1: string}
     */
    public function readStreams(mixed $stdout, mixed $stderr, callable $output): array
    {
        return $this->readCommandStreams($stdout, $stderr, $output, 5);
    }

    /**
     * Get the monotonic clock, moved by the test's offset.
     */
    protected function monotonicSeconds(): float
    {
        return parent::monotonicSeconds() + $this->clockOffset;
    }

    /**
     * Open local streams for SSH2 channels.
     */
    protected function callSsh2(string $function, mixed ...$parameters): mixed
    {
        return match ($function) {
            'ssh2_shell', 'ssh2_tunnel', 'ssh2_sftp' => fopen('php://temp', 'r+'),
            default => true,
        };
    }
}

class SessionObservingLocalForward extends LocalForward
{
    /**
     * Borrowed session counts seen as each bridge starts.
     *
     * @var list<int>
     */
    public array $borrowed = [];

    public Channel $bridging;

    public Channel $finishBridges;

    public bool $finished = false;

    /**
     * Create a local forward that observes the single-session pool.
     */
    public function __construct(
        PendingConnection $connection,
        protected DatabasePool $sessions,
    ) {
        parent::__construct($connection, '127.0.0.1', 0, 'db.internal', 5432);

        $this->bridging = new Channel(1);
        $this->finishBridges = new Channel(1);
    }

    /**
     * Record the pool, then hold the bridge open until the test finishes it.
     */
    protected function bridge(mixed $left, mixed $right): void
    {
        $this->borrowed[] = $this->sessions->getBorrowedCount();
        $this->bridging->push(true);
        $this->finishBridges->pop();
        // A finishing bridge yields at least once, so only a stop that joins it sees it finish.
        usleep(1_000);
        $this->finished = true;
    }
}

class SessionReleaseSftp extends Sftp
{
    /**
     * Create an SFTP handle over the in-memory test wrapper.
     */
    public function __construct()
    {
        parent::__construct(true);
    }

    /**
     * Map a remote path onto the in-memory test wrapper.
     */
    protected function wrapperPath(string $remotePath): string
    {
        return SessionReleaseSftpWrapper::SCHEME . '://' . $this->absolutePath($remotePath);
    }

    /**
     * Answer for the extension function while keeping the seam's own release.
     */
    protected function callSftp(string $function, mixed ...$parameters): mixed
    {
        return parent::callSftp('is_string', $function);
    }
}

class SessionReleaseSftpWrapper
{
    public const string SCHEME = 'ssh-session-release';

    public mixed $context;

    /**
     * Open an empty file.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Read nothing from the empty file.
     */
    public function stream_read(int $count): string
    {
        return '';
    }

    /**
     * Accept written bytes.
     */
    public function stream_write(string $data): int
    {
        return strlen($data);
    }

    /**
     * Report the end of the empty file.
     */
    public function stream_eof(): bool
    {
        return true;
    }

    /**
     * Describe the empty file.
     *
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['mode' => 0100644, 'size' => 0];
    }

    /**
     * Describe any path as an empty file.
     *
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0100644, 'size' => 0];
    }

    /**
     * Open an empty directory.
     */
    public function dir_opendir(string $path, int $options): bool
    {
        return true;
    }

    /**
     * Read no directory entries.
     */
    public function dir_readdir(): false
    {
        return false;
    }

    /**
     * Close the directory.
     */
    public function dir_closedir(): bool
    {
        return true;
    }
}

class SessionReleaseSshDriver implements Driver
{
    /**
     * Create a driver that always connects to the given connection.
     */
    public function __construct(
        protected Connection $connection,
    ) {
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
        return $this->connection;
    }
}

class SessionObservingSshConnection extends Connection
{
    /**
     * Borrowed session counts seen by each command.
     *
     * @var list<int>
     */
    public array $borrowed = [];

    /**
     * Create a fake connection that observes the single-session pool.
     */
    public function __construct(
        protected DatabasePool $sessions,
    ) {
        parent::__construct();
    }

    /**
     * Record the pool while the command would wait on the server.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->borrowed[] = $this->sessions->getBorrowedCount();

        return CommandResult::success(command: $command);
    }

    /**
     * Disconnect the fake connection.
     */
    public function disconnect(): void
    {
    }
}
