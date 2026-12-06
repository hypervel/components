<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Contracts\ResolvesGovernanceLimits;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Events\ConnectionReleased;
use Hypervel\Ssh\Events\DirectorySynced;
use Hypervel\Ssh\Events\FileDownloaded;
use Hypervel\Ssh\Events\FileTransferFailed;
use Hypervel\Ssh\Events\FileUploaded;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\Events\SessionDisconnected;
use Hypervel\Ssh\Exceptions\OperationCancelledException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Facades\Ssh;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\SshManager;
use Hypervel\Support\Facades\ParallelTesting;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use Throwable;

use function array_column;
use function array_keys;
use function count;
use function file_put_contents;
use function max;
use function preg_match;
use function str_starts_with;

class SshFakeTest extends TestCase
{
    /**
     * Assert fake commands return configured results and are recorded.
     */
    public function testFakeRecordsCommands(): void
    {
        Ssh::fake([
            'uptime' => CommandResult::success('up 42 days', command: 'uptime'),
        ]);

        $result = Ssh::to('node.internal')->group('app')->limits(rate: 1)->run('uptime');

        $this->assertSame('up 42 days', $result->output());
        Ssh::assertRan('uptime');
        Ssh::assertRanTimes('uptime', 1);
        Ssh::assertDidntRun('hostname');
    }

    public function testFakeMatchesTheSudoCommandRenderedByTheBuilder(): void
    {
        $fake = Ssh::fake();

        Ssh::to('node')->session(function (Session $session) use ($fake): void {
            $command = $session->command('id')->sudo('test-password');
            $fake->fake([$command->toString() => CommandResult::success('matched')]);

            $this->assertSame('matched', $command->run()->output());
            Ssh::assertRan($command->toString());
        });
    }

    /**
     * Assert fake session events retain the logical checkout identity.
     */
    public function testFakeSessionEventsUseTheConfiguredCheckoutIdentity(): void
    {
        $observed = [];
        $events = $this->app->make('events');
        $events->listen(SessionConnected::class, function (SessionConnected $event) use (&$observed): void {
            $observed[] = ['connected', $event];
        });
        $events->listen(ConnectionReleased::class, function (ConnectionReleased $event) use (&$observed): void {
            $observed[] = ['released', $event];
        });
        $events->listen(SessionDisconnected::class, function (SessionDisconnected $event) use (&$observed): void {
            $observed[] = ['disconnected', $event];
        });
        Ssh::fake();

        $connection = Ssh::to('node.internal')
            ->as('deploy')
            ->port(2222)
            ->operationId('fake-operation')
            ->limits(perTarget: 1);
        $connection->session(function (Session $outer) use ($connection): void {
            (clone $connection)->session(function (Session $inner) use ($outer): void {
                $this->assertSame($outer, $inner);
                $inner->run('uptime');
            });
        });

        $this->assertSame(['connected', 'released', 'disconnected'], array_column($observed, 0));

        foreach ($observed as [, $event]) {
            $this->assertSame('fake-operation', $event->operationId);
            $this->assertSame('node.internal', $event->target->host);
            $this->assertSame(2222, $event->target->port);
            $this->assertSame('deploy', $event->target->username);
        }

        $this->assertFalse($observed[0][1]->reused);
        $this->assertFalse($observed[1][1]->pooled);
    }

    /**
     * Assert fake commands stream configured output without retaining it when capture is disabled.
     */
    public function testFakeStreamsCommandsWithoutCapture(): void
    {
        Ssh::fake([
            'uptime' => CommandResult::success('stdout', 'stderr', 'uptime'),
        ]);
        $received = new SshFakeOutputRecorder;

        $result = Ssh::to('node.internal')->run(
            'uptime',
            [$received, 'record'],
            capture: false,
        );

        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertSame([
            [StreamType::Stdout, 'stdout'],
            [StreamType::Stderr, 'stderr'],
        ], $received->chunks);
        Ssh::assertRan(function ($command, CommandResult $recordedResult): bool {
            $this->assertSame('', $recordedResult->output());
            $this->assertSame('', $recordedResult->errorOutput());

            return true;
        });
    }

    /**
     * Assert stray command prevention rejects unmatched commands.
     */
    public function testPreventStrayCommandsRejectsUnmatchedCommands(): void
    {
        Ssh::fake(['uptime' => CommandResult::success()]);
        Ssh::preventStrayCommands();

        $this->expectException(RuntimeException::class);

        Ssh::to('node.internal')->run('hostname');
    }

    /**
     * Assert fake transfers use one shared remote filesystem and record real results.
     */
    public function testFakeTransfersUseSharedRemoteFilesystem(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('SshFakeTransfers');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory . '/app');
        $filesystem->ensureDirectoryExists($directory . '/sync');
        file_put_contents($directory . '/archive.tar.gz', 'archive');
        file_put_contents($directory . '/app/index.php', '<?php');
        file_put_contents($directory . '/sync/config.php', 'config');

        try {
            Ssh::fake();
            Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
                fn (Sftp $sftp) => $sftp->put('/tmp/log.txt', 'remote log'),
            ));

            $this->assertSame(7, Ssh::to('node.internal')->upload($directory . '/archive.tar.gz', '/tmp/archive.tar.gz'));
            $this->assertSame(10, Ssh::to('node.internal')->download('/tmp/log.txt', $directory . '/log.txt'));
            $this->assertSame(1, Ssh::to('node.internal')->uploadDirectory($directory . '/app', '/tmp/app')->count());
            $this->assertSame(['config.php' => 6], Ssh::to('node.internal')->sync(
                $directory . '/sync',
                '/tmp/sync',
                delete: true,
                checksum: true,
            )->uploaded());
            Ssh::to('node.internal')->rsync($directory . '/app', '/tmp/rsync')->delete()->run();

            $this->assertSame('remote log', file_get_contents($directory . '/log.txt'));
            $this->assertSame('archive', Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
                fn (Sftp $sftp): string => $sftp->get('/tmp/archive.tar.gz'),
            )));
            $this->assertTrue(Ssh::to('node.internal')->session(fn ($session) => $session->sftp(
                fn (Sftp $sftp): bool => $sftp->exists('/tmp/app/index.php'),
            )));

            Ssh::assertUploaded($directory . '/archive.tar.gz', '/tmp/archive.tar.gz');
            Ssh::assertDownloaded('/tmp/log.txt', $directory . '/log.txt');
            Ssh::assertUploadedDirectory($directory . '/app', '/tmp/app');
            Ssh::assertSyncedTo($directory . '/sync', '/tmp/sync');
            Ssh::assertRsyncRan(fn ($rsync) => $rsync->source() === $directory . '/app'
                && $rsync->destination() === '/tmp/rsync'
                && $rsync->deleteEnabled());
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    /**
     * Assert fake transfers dispatch success and failure events.
     */
    public function testFakeTransfersDispatchEvents(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('SshFakeTransferEvents');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory . '/source');
        file_put_contents($directory . '/source.txt', 'source');
        file_put_contents($directory . '/source/nested.txt', 'nested');
        $events = [];
        $dispatcher = $this->app->make('events');

        foreach ([FileUploaded::class, FileDownloaded::class, DirectorySynced::class, FileTransferFailed::class] as $event) {
            $dispatcher->listen($event, function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }

        try {
            Ssh::fake();
            $connection = Ssh::to('node.internal')->operationId('fake-transfer');
            $connection->upload($directory . '/source.txt', '/tmp/source.txt');
            $connection->download('/tmp/source.txt', $directory . '/download.txt');
            $connection->uploadDirectory($directory . '/source', '/tmp/source');

            try {
                $connection->download('/tmp/missing.txt', $directory . '/missing.txt');
                $this->fail('Expected the missing fake download to fail.');
            } catch (SftpException) {
                $this->addToAssertionCount(1);
            }

            $this->assertCount(4, $events);
            $this->assertInstanceOf(FileUploaded::class, $events[0]);
            $this->assertInstanceOf(FileDownloaded::class, $events[1]);
            $this->assertInstanceOf(DirectorySynced::class, $events[2]);
            $this->assertInstanceOf(FileTransferFailed::class, $events[3]);

            foreach ($events as $event) {
                $this->assertSame('fake-transfer', $event->operationId);
            }
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    /**
     * Assert failed fake transfers are not recorded as successes.
     */
    public function testFailedFakeTransferIsNotRecorded(): void
    {
        Ssh::fake();
        $localPath = ParallelTesting::tempDir('SshFakeMissingDownload') . '/missing.txt';
        $caughtException = null;

        try {
            Ssh::to('node.internal')->download('/tmp/missing.txt', $localPath);
        } catch (SftpException $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf(SftpException::class, $caughtException);
        Ssh::assertDidntDownload('/tmp/missing.txt', $localPath);
    }

    /**
     * Assert sudo uploads write their final fake path without an internal command.
     */
    public function testFakeSudoUploadModelsFinalFilesystemState(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('SshFakeSudoUpload');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $localPath = $directory . '/executable';
        file_put_contents($localPath, 'executable');
        chmod($localPath, 0750);

        try {
            Ssh::fake(['expected-command' => CommandResult::success()]);
            Ssh::preventStrayCommands();

            $this->assertSame(10, Ssh::to('node.internal')->upload(
                $localPath,
                '/tmp/executable',
                sudo: true,
                owner: 'root:root',
            ));
            Ssh::assertDidntRun(fn (): bool => true);

            Ssh::to('node.internal')->session(fn ($session) => $session->sftp(function (Sftp $sftp): void {
                $this->assertSame('executable', $sftp->get('/tmp/executable'));
                $this->assertSame(0750, $sftp->attributes('/tmp/executable')->mode() & 0777);
            }));
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    /**
     * Assert manager fake configuration reaches fake connections.
     */
    public function testFakeConnectionUsesConfiguredTransferValues(): void
    {
        $this->app->make('config')->set('ssh.transfers.buffer_size', 17);
        $this->app->make('config')->set('ssh.transfers.remote_temp_dir', '/var/tmp/ssh');
        $fake = Ssh::fake();
        $connection = $fake->connect(
            $this->app->make(SshManager::class)->to('node.internal'),
            new OperationContext('fake-operation', null, 60, 30),
        );
        $reflection = new ReflectionClass($connection);

        $this->assertSame(17, $reflection->getProperty('transferBufferSize')->getValue($connection));
        $this->assertSame('/var/tmp/ssh', $connection->remoteTemporaryDirectory());
    }

    /**
     * Assert fake temporary scripts use the configured directory and remove their file.
     */
    public function testFakeTemporaryScriptsUseConfiguredDirectoryAndCleanUp(): void
    {
        $this->app->make('config')->set('ssh.transfers.remote_temp_dir', '/var/tmp/ssh');
        Ssh::fake();

        $result = Ssh::to('node.internal')->session(
            fn ($session): CommandResult => $session->script('echo ok')->asTemporaryFile()->run(),
        );

        $this->assertTrue($result->successful());
        Ssh::assertRan(fn ($command): bool => preg_match(
            "/^'\\/bin\\/bash' '\\/var\\/tmp\\/ssh\\/hypervel-ssh-script-[a-f0-9]{16}\\.sh'$/",
            $command->command,
        ) === 1);
        $this->assertSame([], Ssh::to('node.internal')->session(
            fn ($session): array => $session->sftp(fn (Sftp $sftp): array => $sftp->files('/var/tmp/ssh')),
        ));
    }

    /**
     * Assert fake commands can run asynchronously.
     */
    public function testFakeRunsCommandsAsynchronously(): void
    {
        Ssh::fake([
            'uptime' => CommandResult::success('up', command: 'uptime'),
        ]);

        $operation = Ssh::to('node.internal')->runAsync('uptime');

        $this->assertSame('up', $operation->wait()->output());
        Ssh::assertRan('uptime');
    }

    /**
     * Assert pool fan-out runs against every target.
     */
    public function testFakeRunsFanOutPoolCommands(): void
    {
        Ssh::fake([
            'uptime' => CommandResult::success('up', command: 'uptime'),
        ]);

        $results = Ssh::pool(['node-a', 'node-b'])
            ->concurrency(2)
            ->run('uptime');

        $this->assertSame([0, 1], array_keys($results));
        $this->assertSame('up', $results[0]->output());
        $this->assertSame('up', $results[1]->output());
        Ssh::assertRanTimes('uptime', 2);
    }

    /**
     * Assert fan-out preserves sparse, string, and duplicate-target keys.
     */
    public function testFanOutPoolPreservesCallerKeys(): void
    {
        Ssh::fake([
            'uptime' => CommandResult::success('up', command: 'uptime'),
        ]);

        $results = Ssh::pool([
            7 => new SshFakeTestTarget('node.internal', 22),
            'primary' => new SshFakeTestTarget('node.internal', 22),
            19 => new SshFakeTestTarget('node.internal', 2222),
        ])
            ->concurrency(3)
            ->run('uptime');

        $this->assertSame([7, 'primary', 19], array_keys($results));
        Ssh::assertRanTimes('uptime', 3);
    }

    /**
     * Assert implicit fan-out uses the strictest positive target limit regardless of ordering.
     */
    public function testFanOutPoolUsesStrictestPositiveLimitRegardlessOfOrder(): void
    {
        $this->app->make('config')->set('ssh.governance.policy', SshFakeFanOutPolicy::class);

        $this->assertPeakFanOutConcurrency([
            'limit-three',
            'limit-zero',
            'limit-two',
            'limit-four',
        ], 2);
        $this->assertPeakFanOutConcurrency([
            'limit-four',
            'limit-two',
            'limit-zero',
            'limit-three',
        ], 2);
    }

    /**
     * Assert implicit fan-out falls back to the configured default when no target has a positive limit.
     */
    public function testFanOutPoolUsesConfiguredDefaultWithoutPositiveLimits(): void
    {
        $this->app->make('config')->set('ssh.governance.policy', SshFakeFanOutPolicy::class);
        $this->app->make('config')->set('ssh.governance.fanout_concurrency', 2);

        $this->assertPeakFanOutConcurrency([
            'limit-zero',
            'limit-zero-a',
            'limit-zero-b',
        ], 2);
    }

    /**
     * Assert an explicit fan-out concurrency takes precedence over target limits.
     */
    public function testFanOutPoolExplicitConcurrencyTakesPrecedence(): void
    {
        $this->app->make('config')->set('ssh.governance.policy', SshFakeFanOutPolicy::class);

        $this->assertPeakFanOutConcurrency([
            'limit-one',
            'limit-one-a',
            'limit-one-b',
            'limit-one-c',
        ], 3, 3);
    }

    /**
     * Assert pool fan-out applies shared connection options to string targets.
     */
    public function testFanOutPoolAppliesSharedConnectionOptions(): void
    {
        Ssh::fake([
            'whoami' => CommandResult::success('deploy', command: 'whoami'),
        ]);

        Ssh::pool(['node-a'])
            ->as('deploy')
            ->usingPassword('secret')
            ->group('tenant:1')
            ->concurrency(1)
            ->run('whoami');

        Ssh::assertRan(function ($command): bool {
            $this->assertSame('node-a', $command->host());
            $this->assertSame('deploy', $command->target->username);
            $this->assertSame('tenant:1', $command->target->group);

            return true;
        });
    }

    /**
     * Assert pooling preserves connection-specific settings without mutating the original.
     */
    public function testFanOutPreservesPendingTargets(): void
    {
        Ssh::fake();
        $target = Ssh::to('node-a')->as('deploy')->group('tenant:1');
        Ssh::pool([$target])->as('worker')->run('uptime');

        Ssh::assertRan(fn ($command): bool => $command->target->group === 'tenant:1' && $command->target->username === 'worker');
        $this->assertSame('deploy', $target->username());
    }

    /**
     * Assert fan-out options reject invalid numeric values immediately.
     */
    public function testFanOutPoolRejectsInvalidNumericOptions(): void
    {
        $pool = Ssh::pool([]);
        $operations = [
            fn () => $pool->concurrency(0),
            fn () => $pool->port(0),
            fn () => $pool->connectTimeout(INF),
            fn () => $pool->authTimeout(0.0),
            fn () => $pool->timeout(0),
            fn () => $pool->readTimeout(0),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected fan-out numeric validation to fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Assert local group cancellation cancels in-flight async commands.
     */
    public function testCancelLocalGroupCancelsAsyncCommands(): void
    {
        $started = new Channel(1);
        $release = new Channel(1);
        Ssh::fake([
            'sleep' => function () use ($started, $release): CommandResult {
                $started->push(true);
                $release->pop();

                return CommandResult::success(command: 'sleep');
            },
        ]);

        $operation = Ssh::to('node.internal')->group('runbook:1')->runAsync('sleep');
        $operationStarted = $started->pop(1);
        Ssh::cancelLocalGroup('runbook:1');
        $release->close();
        $exception = null;

        try {
            $operation->wait();
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        $this->assertTrue($operationStarted, 'The fake SSH command did not start before cancellation.');
        $this->assertInstanceOf(OperationCancelledException::class, $exception);
    }

    /**
     * Assert a fan-out command reaches, but never exceeds, its expected concurrency.
     *
     * @param array<int|string, SshTarget|string> $targets
     */
    protected function assertPeakFanOutConcurrency(
        array $targets,
        int $expected,
        ?int $concurrency = null,
    ): void {
        $entered = new Channel(count($targets));
        $release = new Channel(1);
        $observer = new SshFakeFanOutConcurrencyObserver($entered, $release);
        Ssh::fake(fn (): CommandResult => $observer->run());
        $pool = Ssh::pool($targets);

        if ($concurrency !== null) {
            $pool->concurrency($concurrency);
        }

        $ownerException = null;
        $ownerCoroutineId = Coroutine::create(function () use ($pool, &$ownerException): void {
            try {
                $pool->run('uptime');
            } catch (Throwable $throwable) {
                $ownerException = $throwable;
            }
        });
        $observed = 0;
        $unexpectedEntries = 0;
        $joined = false;

        try {
            // Every signalled entrant stays active at the release barrier, so these are simultaneous entries.
            while ($observed < $expected && $entered->pop(1) === true) {
                ++$observed;
            }

            // The queued count catches eager over-admission; peak also catches a lazy extra entrant.
            $unexpectedEntries = $entered->length();
        } finally {
            $release->close();
            $joined = Coroutine::join([$ownerCoroutineId], 1);
        }

        $this->assertSame(
            $expected,
            $observed,
            "Expected {$expected} concurrent fan-out entries, observed {$observed}.",
        );
        $this->assertSame(0, $unexpectedEntries, 'Fan-out admitted more operations than its concurrency limit.');
        $this->assertTrue($joined, 'The fan-out owner coroutine did not terminate.');
        $this->assertNull($ownerException, 'The fan-out owner coroutine failed.');
        $this->assertSame($expected, $observer->peak);
    }
}

class SshFakeOutputRecorder
{
    /**
     * @var array<int, array{StreamType, string}>
     */
    public array $chunks = [];

    /**
     * Record one streamed fake command chunk.
     */
    public function record(StreamType $stream, string $chunk): void
    {
        $this->chunks[] = [$stream, $chunk];
    }
}

class SshFakeTestTarget implements SshTarget
{
    public function __construct(
        protected string $host,
        protected int $port,
    ) {
    }

    /**
     * Get the SSH host.
     */
    public function sshHost(): string
    {
        return $this->host;
    }

    /**
     * Get the SSH port.
     */
    public function sshPort(): int
    {
        return $this->port;
    }

    /**
     * Get the SSH username.
     */
    public function sshUsername(): ?string
    {
        return null;
    }

    /**
     * Get the SSH credential.
     */
    public function sshCredential(): ?Credential
    {
        return null;
    }

    /**
     * Get the pinned host-key fingerprint.
     */
    public function sshHostKeyFingerprint(): ?HostKeyFingerprint
    {
        return null;
    }
}

class SshFakeFanOutPolicy implements ResolvesGovernanceLimits
{
    /**
     * Resolve host-specific fan-out limits.
     */
    public function resolveGovernanceLimits(SshTarget $target, ?string $group): GovernanceLimits
    {
        $fanout = match (true) {
            str_starts_with($target->sshHost(), 'limit-zero') => 0,
            str_starts_with($target->sshHost(), 'limit-one') => 1,
            $target->sshHost() === 'limit-two' => 2,
            $target->sshHost() === 'limit-three' => 3,
            $target->sshHost() === 'limit-four' => 4,
        };

        return new GovernanceLimits(fanout: $fanout);
    }
}

class SshFakeFanOutConcurrencyObserver
{
    public int $active = 0;

    public int $peak = 0;

    public function __construct(
        protected Channel $entered,
        protected Channel $release,
    ) {
    }

    /**
     * Run one observed fake command.
     */
    public function run(): CommandResult
    {
        ++$this->active;
        $this->peak = max($this->peak, $this->active);
        $this->entered->push(true);

        try {
            $this->release->pop();
        } finally {
            --$this->active;
        }

        return CommandResult::success('up', command: 'uptime');
    }
}
