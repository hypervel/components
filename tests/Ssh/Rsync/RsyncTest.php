<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Rsync;

use ErrorException;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Contracts\Process\InvokedProcess;
use Hypervel\Contracts\Process\ProcessResult as ProcessResultContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Process\Factory as ProcessFactory;
use Hypervel\Process\PendingProcess;
use Hypervel\Ssh\Algorithms\Cipher;
use Hypervel\Ssh\Algorithms\KeyExchange;
use Hypervel\Ssh\Algorithms\Mac;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Events\RsyncExecuted;
use Hypervel\Ssh\Events\RsyncFailed;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Keys\KeyPair;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Rsync\Rsync;
use Hypervel\Ssh\SshManager;
use Hypervel\Support\Facades\Process;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\Ssh\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_key_last;
use function array_search;
use function array_shift;
use function array_slice;
use function dirname;
use function glob;
use function is_array;
use function preg_match;
use function realpath;
use function sprintf;
use function substr;

#[WithConfig('ssh.governance.per_target_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_rate', 0)]
#[WithConfig('ssh.rsync.known_hosts_file', '/tmp/hypervel-rsync-known-hosts')]
class RsyncTest extends TestCase
{
    use VerifiesDoubles;

    protected string $tempDir;

    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('SshRsyncTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);
        FilesystemFunctions::reset();
    }

    protected function tearDown(): void
    {
        FilesystemFunctions::reset();
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Assert rsync command contains selected flags and SSH transport.
     */
    public function testRsyncCommandContainsFlagsAndTransport(): void
    {
        $command = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->port(2222)
            ->rsync('/local/app/', '/srv/app')
            ->archive()
            ->delete()
            ->partial()
            ->compress()
            ->exclude('.git')
            ->command();

        $this->assertSame([
            'rsync',
            '--archive',
            '--delete',
            '--partial',
            '--compress',
            '--exclude',
            '.git',
            '--secluded-args',
            '-e',
            "'ssh' '-p' '2222' '-o' 'BatchMode=yes' '-o' 'ConnectTimeout=10' '-o' 'StrictHostKeyChecking=accept-new' '-o' 'UserKnownHostsFile=\"/tmp/hypervel-rsync-known-hosts\"'",
            '--',
            '/local/app/',
            'deploy@node.internal:/srv/app',
        ], $command);
    }

    /**
     * Assert rsync uses its configured executable and rounds connect timeouts up for OpenSSH.
     */
    public function testRsyncUsesConfiguredBinaryAndRoundsConnectTimeoutUp(): void
    {
        $this->app->make('config')->set('ssh.rsync.binary', '/opt/rsync/bin/rsync');

        $command = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->connectTimeout(0.25)
            ->rsync('/local/app/', '/srv/app')
            ->command();

        $this->assertSame('/opt/rsync/bin/rsync', $command[0]);

        $transport = $command[array_search('-e', $command, true) + 1];
        $this->assertIsString($transport);
        $this->assertStringContainsString("'ConnectTimeout=1'", $transport);

        $command = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->connectTimeout(2.5)
            ->rsync('/local/app/', '/srv/app')
            ->command();

        $transport = $command[array_search('-e', $command, true) + 1];
        $this->assertIsString($transport);
        $this->assertStringContainsString("'ConnectTimeout=3'", $transport);
    }

    /**
     * Assert rsync rejects an empty configured executable.
     */
    public function testRsyncRejectsEmptyConfiguredBinary(): void
    {
        $this->app->make('config')->set('ssh.rsync.binary', '');

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('Configuration value for key [ssh.rsync.binary] must not be empty.');

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    /**
     * Assert rsync brackets IPv6 hosts in scp-style destinations.
     */
    public function testRsyncBracketsIpv6RemoteDestination(): void
    {
        $command = $this->app->make(SshManager::class)
            ->to('2001:db8::42')
            ->as('deploy')
            ->rsync('/local/app/', '/srv/app')
            ->command();

        $this->assertSame('deploy@[2001:db8::42]:/srv/app', $command[array_key_last($command)]);
    }

    /**
     * Assert host-key verification can be explicitly disabled for rsync.
     */
    public function testRsyncCanDisableHostKeyVerificationExplicitly(): void
    {
        $command = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->withoutHostKeyVerification()
            ->rsync('/local/app/', '/srv/app')
            ->command();

        $transport = $command[array_search('-e', $command, true) + 1];
        $this->assertIsString($transport);
        $this->assertStringContainsString("'StrictHostKeyChecking=no'", $transport);
        $this->assertStringContainsString("'UserKnownHostsFile=/dev/null'", $transport);
    }

    /**
     * Assert accept-new requires an application-managed OpenSSH known-hosts file.
     */
    public function testRsyncAcceptNewRequiresKnownHostsFile(): void
    {
        $this->app->make('config')->set('ssh.rsync.known_hosts_file', null);

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('rsync accept-new host-key verification requires an explicit application-managed OpenSSH known-hosts file.');

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->verifyFingerprint('old-pin')
            ->acceptNewHostKeys()
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    /**
     * Assert strict verification uses the configured application-managed known-hosts file.
     */
    #[WithConfig('ssh.host_key.policy', 'strict')]
    public function testRsyncStrictVerificationUsesKnownHostsFile(): void
    {
        $command = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->knownHostsFile("/srv/app/it's mine/known_hosts")
            ->command();

        $transport = $command[array_search('-e', $command, true) + 1];
        $this->assertIsString($transport);
        $this->assertStringContainsString("'StrictHostKeyChecking=yes'", $transport);
        $this->assertStringContainsString("'UserKnownHostsFile=\"/srv/app/it''s mine/known_hosts\"'", $transport);
    }

    /**
     * Assert strict verification rejects a missing known-hosts file configuration.
     */
    #[WithConfig('ssh.host_key.policy', 'strict')]
    public function testRsyncStrictVerificationRequiresKnownHostsFile(): void
    {
        $this->app->make('config')->set('ssh.rsync.known_hosts_file', null);

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('rsync strict host-key verification requires an explicit application-managed OpenSSH known-hosts file.');

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    /**
     * Assert pinned host-key verification fails closed for rsync.
     */
    public function testRsyncFailsClosedForPinnedHostKeyVerification(): void
    {
        $this->expectException(SshException::class);

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->verifyFingerprint('abc123')
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    /**
     * Assert custom host-key verification fails closed for rsync.
     */
    public function testRsyncFailsClosedForCustomHostKeyVerification(): void
    {
        $this->expectException(SshException::class);

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->verifyHostKeyUsing(fn (): bool => true)
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    #[TestWith(['-invalid'])]
    #[TestWith(['node/app'])]
    #[TestWith(['deploy@node'])]
    #[TestWith(['[node]'])]
    public function testRsyncRejectsAnAmbiguousHost(string $host): void
    {
        $this->expectException(SshException::class);

        $this->app->make(SshManager::class)->to($host)->rsync('/local/app/', '/srv/app')->command();
    }

    public function testColonPrefixedPathUsesTheSshTransport(): void
    {
        $command = $this->app->make(SshManager::class)->to('fe80::1%eth0')->as('deploy')->rsync('log:today', ':data')->command();

        $this->assertSame(['./log:today', 'deploy@[fe80::1%eth0]:./:data'], array_slice($command, -2));
    }

    /**
     * Assert password authentication fails closed for rsync.
     */
    public function testRsyncRejectsPasswordAuthentication(): void
    {
        $this->expectException(SshException::class);
        $this->expectExceptionMessage('rsync does not support password authentication.');

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->usingPassword('secret')
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    /**
     * Assert bastion routes fail closed for rsync.
     */
    public function testRsyncRejectsBastionRoutes(): void
    {
        $this->expectException(SshException::class);
        $this->expectExceptionMessage('rsync does not support SSH bastions.');

        $manager = $this->app->make(SshManager::class);
        $manager->to('node.internal')
            ->through($manager->to('bastion.internal'))
            ->rsync('/local/app/', '/srv/app')
            ->command();
    }

    /**
     * Assert rsync translates symmetric algorithm policy to OpenSSH options.
     */
    public function testRsyncTranslatesSymmetricAlgorithmPolicy(): void
    {
        $command = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->algorithms(fn ($algorithms) => $algorithms
                ->keyExchange(KeyExchange::Curve25519Sha256)
                ->ciphers(Cipher::Aes256Ctr)
                ->macs(Mac::HmacSha2_256Etm))
            ->rsync('/local/app/', '/srv/app')
            ->command();

        $transport = $command[array_search('-e', $command, true) + 1];
        $this->assertIsString($transport);

        $this->assertStringContainsString("'KexAlgorithms=curve25519-sha256'", $transport);
        $this->assertStringContainsString("'Ciphers=aes256-ctr'", $transport);
        $this->assertStringContainsString("'MACs=hmac-sha2-256-etm@openssh.com'", $transport);
    }

    /**
     * Assert rsync runs through the Process package.
     */
    public function testRsyncRunsThroughProcessPackage(): void
    {
        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        $result = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->archive()
            ->run();

        $this->assertTrue($result->successful());
        Process::assertRan(fn ($process) => is_array($process->command) && $process->command[0] === 'rsync');
    }

    /**
     * Assert rsync uses its configured long-running process timeout.
     */
    public function testRsyncUsesConfiguredTimeout(): void
    {
        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === 3600);
    }

    /**
     * Assert a fluent rsync timeout overrides configuration.
     */
    public function testRsyncUsesFluentTimeout(): void
    {
        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->timeout(120)
            ->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === 120);
    }

    /**
     * Assert forever deliberately disables the Process timeout.
     */
    public function testRsyncCanRunForever(): void
    {
        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->timeout(120)
            ->forever()
            ->run();

        Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === null);
    }

    /**
     * Assert finite rsync timeouts must be positive.
     */
    public function testRsyncRejectsNonPositiveTimeout(): void
    {
        $this->expectException(SshException::class);

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->timeout(0);
    }

    /**
     * Assert rsync holds governance for the process and stops it when the lease is lost.
     */
    public function testRsyncGovernsProcessAndStopsItWhenLeaseIsLost(): void
    {
        $limits = new GovernanceLimits(perTarget: 1, perGroup: 2);
        $lease = Double::for(ConnectionLease::class)->strict();
        $governor = Double::for(ConnectionGovernor::class)->strict();
        $result = Double::for(ProcessResultContract::class)->strict();
        $invokedProcess = Double::for(InvokedProcess::class)->strict();
        $pendingProcess = Double::for(PendingProcess::class)->strict();
        $processFactory = Double::for(ProcessFactory::class)->strict();

        $governor->expects('resolveLimits')->returns($limits);
        $governor->expects('gateRate')->with('tenant:1', Argument::same($limits))->ordered();
        $governor->expects('acquire')->with(Argument::type(PendingConnection::class), Argument::same($limits))->ordered()->returns($lease);
        $governor->expects('leaseRefreshInterval')->returns(30);
        $lease->expects('hasLeases')->returns(true);
        $lease->expects('ensureRemaining')->with(30);
        $lease->expects('startRefreshing')->with(30, Argument::capture($onLost));
        $lease->expects('ensureActive')->times(2);
        $lease->expects('release');

        $processFactory->expects('newPendingProcess')->returns($pendingProcess);
        $pendingProcess->expects('timeout')->with(3600);
        $pendingProcess->expects('start')->with(Argument::type('array'))->returns($invokedProcess);
        $invokedProcess->expects('stop')->with(0.0)->returns(null);
        $invokedProcess->expects('wait')->resolves(static function () use (&$onLost, $result): ProcessResultContract {
            $onLost();

            return $result;
        });
        $result->expects('failed')->returns(false);

        $this->app->instance(ConnectionGovernor::class, $governor);
        $this->app->instance(ProcessFactory::class, $processFactory);

        $actual = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->group('tenant:1')
            ->rsync('/local/app/', '/srv/app')
            ->run();

        $this->assertSame($result, $actual);
    }

    public function testRsyncDoesNotLaunchWhenRenewalFailsToStart(): void
    {
        Process::fake();
        $slot = Double::for(RefreshableLease::class)->strict();
        $slot->expects('release')->returns(true);
        $this->governRsyncWith(new ConnectionLease([$slot]));
        Coroutine::afterCreated(static fn () => throw new CanceledException);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->rsync('/local/app/', '/srv/app')->run();
            $this->fail('Expected renewal to fail.');
        } catch (ConcurrencyLimitException) {
            Process::assertNothingRan();
        }
    }

    #[TestWith([null])]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRsyncStopsProcessWhenLeaseIsLostDuringLaunch(?bool $canceled): void
    {
        $slot = Double::for(RefreshableLease::class)->strict();
        $slot->expects('refresh')->returns(false);
        $slot->expects('release')->returns(true);
        $lease = new ConnectionLease([$slot]);
        $this->governRsyncWith($lease);
        $invokedProcess = Double::for(InvokedProcess::class)->strict();
        $pendingProcess = Double::for(PendingProcess::class)->strict();
        $processFactory = Double::for(ProcessFactory::class)->strict();

        $processFactory->expects('newPendingProcess')->returns($pendingProcess);
        $pendingProcess->expects('timeout')->with(3600);
        $pendingProcess->expects('start')->resolves(static function () use ($lease, $invokedProcess): InvokedProcess {
            $lease->refresh();

            return $invokedProcess;
        });
        $cleanup = new RuntimeException('Process cleanup failed.', previous: $canceled ? new CanceledException('Canceled.') : null);
        $stop = $invokedProcess->expects('stop')->with(0.0);
        if ($canceled === null) {
            $stop->returns(null);
        } else {
            $stop->throws($cleanup);
        }
        $invokedProcess->expects('wait')->never();

        $this->app->instance(ProcessFactory::class, $processFactory);

        $this->expectException($canceled === true ? RuntimeException::class : ConcurrencyLimitException::class);
        if ($canceled === true) {
            $this->expectExceptionMessage('Process cleanup failed.');
        }

        $this->app->make(SshManager::class)
            ->to('node.internal')
            ->rsync('/local/app/', '/srv/app')
            ->run();
    }

    /**
     * Supply a held concurrency slot for an rsync transfer.
     */
    protected function governRsyncWith(ConnectionLease $lease): void
    {
        $governor = Double::for(ConnectionGovernor::class)->strict();
        $governor->expects('resolveLimits')->returns(new GovernanceLimits(perTarget: 1));
        $governor->expects('gateRate');
        $governor->expects('acquire')->returns($lease);
        $governor->expects('leaseRefreshInterval')->returns(30);
        $this->app->instance(ConnectionGovernor::class, $governor);
    }

    /**
     * Assert unsupported routes fail before governance and process acquisition.
     */
    public function testRsyncRejectsUnsupportedRouteBeforeAcquiringResources(): void
    {
        $governor = Double::for(ConnectionGovernor::class)->strict();
        $this->app->instance(ConnectionGovernor::class, $governor);
        Process::fake();

        $manager = $this->app->make(SshManager::class);

        try {
            $manager->to('node.internal')
                ->through($manager->to('bastion.internal'))
                ->rsync('/local/app/', '/srv/app')
                ->run();
            $this->fail('Expected the unsupported bastion route to fail.');
        } catch (SshException) {
            Process::assertNothingRan();
        }

        $governor->unused();
    }

    /**
     * Assert process-start failure releases governance and removes the temporary key.
     */
    public function testRsyncProcessStartFailureReleasesLeaseAndRemovesTemporaryKey(): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir);
        $temporaryKeyPath = null;
        $limits = new GovernanceLimits(perTarget: 1);
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('hasLeases')->returns(false);
        $governor = Double::for(ConnectionGovernor::class)->strict();

        $governor->expects('resolveLimits')->returns($limits);
        $governor->expects('gateRate');
        $governor->expects('acquire')->returns($lease);
        $lease->expects('release')->throws(new RuntimeException('release failed'));
        $this->app->instance(ConnectionGovernor::class, $governor);

        Process::fake(function (PendingProcess $process) use (&$temporaryKeyPath): never {
            $this->assertIsArray($process->command);
            $transport = $process->command[array_search('-e', $process->command, true) + 1];
            $this->assertIsString($transport);
            preg_match("/'-i' '([^']+)'/", $transport, $matches);
            $temporaryKeyPath = $matches[1] ?? null;

            throw new RuntimeException('process start failed');
        });

        try {
            $this->app->make(SshManager::class)
                ->to('node.internal')
                ->as('deploy')
                ->usingKey(KeyPair::generate(KeyType::Ed25519)->privateKey())
                ->rsync('/local/app/', '/srv/app')
                ->run();
            $this->fail('Expected process start to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('process start failed', $exception->getMessage());
            $this->assertIsString($temporaryKeyPath);
            $this->assertFileDoesNotExist($temporaryKeyPath);
        }
    }

    /**
     * Assert an invalid temporary-key directory fails before process creation.
     */
    public function testRsyncRejectsInvalidTemporaryKeyDirectory(): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir . '/missing');
        Process::fake();

        try {
            $this->app->make(SshManager::class)
                ->to('node.internal')
                ->usingKey(KeyPair::generate(KeyType::Ed25519)->privateKey())
                ->rsync('/local/app/', '/srv/app')
                ->run();
            $this->fail('Expected the invalid temporary-key directory to fail.');
        } catch (SshException $exception) {
            $this->assertStringContainsString('must be a writable directory', $exception->getMessage());
            Process::assertNothingRan();
        }
    }

    /**
     * Assert successful rsync operations dispatch guarded events.
     */
    public function testRsyncDispatchesExecutedEvent(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(RsyncExecuted::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));
        $this->app->instance('events', $dispatcher);

        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        $rsync = new RsyncWithMonotonicClock(
            connection: $this->app->make(SshManager::class)->to('node.internal'),
            process: $this->app->make(ProcessFactory::class),
            governor: $this->app->make(ConnectionGovernor::class),
            config: $this->app->make('config'),
            events: $dispatcher,
            source: '/local/app/',
            destination: '/srv/app',
        );
        $rsync->monotonicTimes = [10.0, 10.125];

        $result = $rsync->archive()->run();

        $this->assertInstanceOf(RsyncExecuted::class, $event);
        $this->assertSame('/local/app/', $event->source);
        $this->assertSame('/srv/app', $event->destination);
        $this->assertSame(0, $event->exitCode);
        $this->assertSame(125.0, $event->durationMs);

        $this->assertTrue($result->successful());
    }

    /**
     * Assert failed rsync events do not leak temporary key paths.
     */
    public function testRsyncDispatchesFailedEventWithoutTemporaryKeyPath(): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir);
        $temporaryKeyPath = null;
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();

        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->never()->with(RsyncExecuted::class);
        $dispatcher->expects('hasListeners')->with(RsyncFailed::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));
        $this->app->instance('events', $dispatcher);

        Process::fake(function ($process) use (&$temporaryKeyPath) {
            $this->assertIsArray($process->command);
            $transport = $process->command[array_search('-e', $process->command, true) + 1];
            $this->assertIsString($transport);
            preg_match("/'-i' '([^']+)'/", $transport, $matches);
            $temporaryKeyPath = $matches[1] ?? null;

            return Process::result(errorOutput: 'failed', exitCode: 12);
        });

        $result = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingKey($privateKey)
            ->rsync('/local/app/', '/srv/app')
            ->archive()
            ->run();

        $this->assertTrue($result->failed());

        $this->assertInstanceOf(RsyncFailed::class, $event);
        $this->assertSame('/local/app/', $event->source);
        $this->assertSame('/srv/app', $event->destination);
        $this->assertIsString($temporaryKeyPath);
        $this->assertStringNotContainsString($temporaryKeyPath, $event->exception->getMessage());
        $this->assertFileDoesNotExist($temporaryKeyPath);
    }

    /**
     * Assert private-key temp files are 0600 and removed after rsync.
     */
    public function testRsyncTemporaryKeyFileIsSecureAndRemoved(): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir);
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();
        $temporaryKeyPath = null;
        $temporaryKeyMode = null;
        $temporaryKeyContents = null;

        Process::fake(function ($process) use (&$temporaryKeyPath, &$temporaryKeyMode, &$temporaryKeyContents) {
            $this->assertIsArray($process->command);
            $transport = $process->command[array_search('-e', $process->command, true) + 1];
            $this->assertIsString($transport);
            preg_match("/'-i' '([^']+)'/", $transport, $matches);
            $temporaryKeyPath = $matches[1] ?? null;

            $this->assertIsString($temporaryKeyPath);
            $this->assertFileExists($temporaryKeyPath);
            $this->assertSame(realpath($this->tempDir), realpath(dirname($temporaryKeyPath)));
            $temporaryKeyMode = substr(sprintf('%o', fileperms($temporaryKeyPath)), -4);
            $temporaryKeyContents = file_get_contents($temporaryKeyPath);

            return Process::result('sent 42 bytes');
        });

        $result = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->usingKey($privateKey)
            ->rsync('/local/app/', '/srv/app')
            ->archive()
            ->run();

        $this->assertTrue($result->successful());
        $this->assertSame('0600', $temporaryKeyMode);
        $this->assertIsString($temporaryKeyContents);
        $this->assertTrue(PrivateKey::fromString($temporaryKeyContents)->fingerprint()->equals($privateKey->fingerprint()));
        $this->assertIsString($temporaryKeyPath);
        $this->assertFileDoesNotExist($temporaryKeyPath);
    }

    /**
     * Assert temporary-key filesystem warnings retain the SSH exception contract.
     */
    public function testRsyncTemporaryKeyFilesystemWarningsThrowSshExceptions(): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir);
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();

        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        $operations = [
            ['tempnam', 'Unable to create a temporary SSH key file for rsync.'],
            ['chmod', 'Unable to secure the temporary SSH key file for rsync.'],
            ['fopen', 'Unable to open the temporary SSH key file for rsync.'],
            ['unlink', 'Unable to remove the temporary SSH key file for rsync.'],
        ];

        foreach ($operations as [$function, $message]) {
            $failure = new ErrorException("{$function} warning");
            FilesystemFunctions::failNext($function, $failure);

            try {
                $this->app->make(SshManager::class)
                    ->to('node.internal')
                    ->usingKey($privateKey)
                    ->rsync('/local/app/', '/srv/app')
                    ->run();
                $this->fail("Expected the {$function} warning to be normalized.");
            } catch (SshException $exception) {
                $this->assertSame($message, $exception->getMessage());
                $this->assertSame($failure, $exception->getPrevious());
            } finally {
                foreach (glob($this->tempDir . '/hypervel-ssh-rsync-*') as $temporaryKeyPath) {
                    unlink($temporaryKeyPath);
                }
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testKeyCreationFailurePreservesCleanupCancellation(bool $canceled): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir);
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();
        $failure = new RuntimeException('Key write failed.');
        $cleanup = new RuntimeException('Key cleanup failed.', previous: $canceled ? new CanceledException('Canceled.') : null);
        FilesystemFunctions::failNext('fopen', $failure);
        FilesystemFunctions::failNext('unlink', $cleanup);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->usingKey($privateKey)
                ->rsync('/local/app/', '/srv/app')->run();
            $this->fail('Key creation must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $cleanup : $failure, $exception);
        } finally {
            foreach (glob($this->tempDir . '/hypervel-ssh-rsync-*') as $path) {
                unlink($path);
            }
        }
    }

    public function testRsyncTemporaryKeyCancellationKeepsItsIdentity(): void
    {
        $this->app->make('config')->set('ssh.rsync.temp_key_dir', $this->tempDir);
        $privateKey = KeyPair::generate(KeyType::Ed25519)->privateKey();

        Process::fake([
            '*' => Process::result('sent 42 bytes'),
        ]);

        foreach (['tempnam', 'chmod', 'fopen', 'unlink'] as $function) {
            $cancellation = new CanceledException("{$function} canceled");
            FilesystemFunctions::failNext($function, $cancellation);

            try {
                $this->app->make(SshManager::class)
                    ->to('node.internal')
                    ->usingKey($privateKey)
                    ->rsync('/local/app/', '/srv/app')
                    ->run();
                $this->fail("Expected the {$function} cancellation to escape.");
            } catch (CanceledException $exception) {
                $this->assertSame($cancellation, $exception);
            } finally {
                foreach (glob($this->tempDir . '/hypervel-ssh-rsync-*') as $temporaryKeyPath) {
                    unlink($temporaryKeyPath);
                }
            }
        }
    }
}

class RsyncWithMonotonicClock extends Rsync
{
    /**
     * @var list<float>
     */
    public array $monotonicTimes = [];

    /**
     * Get the next monotonic timestamp in seconds.
     */
    protected function monotonicSeconds(): float
    {
        return array_shift($this->monotonicTimes);
    }
}
