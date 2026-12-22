<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Concurrency\CancellationRegistry;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Concurrency\GovernanceLimits;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Events\CommandExecuted;
use Hypervel\Ssh\Exceptions\OperationCancelledException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Testbench\Attributes\WithConfig;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use phpseclib3\Crypt\EC;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_values;
use function Hypervel\Coroutine\parallel;
use function usleep;
use function var_export;

#[WithConfig('ssh.governance.per_target_concurrency', 0)]
#[WithConfig('ssh.governance.per_group_concurrency', 0)]
class PendingConnectionTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([null])]
    #[TestWith(['stop'])]
    #[TestWith(['disconnect'])]
    #[TestWith(['release'])]
    public function testFailedCheckoutCompletesCleanupAndPreservesCancellation(?string $canceledStep): void
    {
        $failure = new RuntimeException('Connected listener failed.');
        $cancellation = new RuntimeException('Cleanup failed.', previous: new CanceledException('Canceled.'));
        $ordinary = new RuntimeException('Ordinary cleanup failure.');
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('hasLeases')->returns(false);
        $lease->expects('ensureActive');
        $lease->expects('stopRefreshing')->throws($canceledStep === 'stop' ? $cancellation : $ordinary);
        $lease->expects('release')->throws($canceledStep === 'release' ? $cancellation : $ordinary);
        $governor = Double::for(ConnectionGovernor::class)->strict();
        $governor->expects('resolveLimits')->returns(new GovernanceLimits);
        $governor->expects('acquire')->returns($lease);
        $this->app->instance(ConnectionGovernor::class, $governor);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('dispatchSessionConnected')->throws($failure);
        $connection->expects('disconnect')->throws($canceledStep === 'disconnect' ? $cancellation : $ordinary);
        $this->fakeDriver($connection);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->connect();
            $this->fail('Checkout must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceledStep === null ? $failure : $cancellation, $exception);
        }
    }

    public function testRenewalStartupFailureReleasesTheSlotBeforeOpeningASshConnection(): void
    {
        $failure = new RuntimeException('Cannot start the renewal coroutine.');
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('hasLeases')->returns(true);
        $lease->expects('startRefreshing')->throws($failure);
        $lease->expects('stopRefreshing');
        $lease->expects('release');

        $governor = Double::for(ConnectionGovernor::class)->strict();
        $governor->expects('resolveLimits')->returns(new GovernanceLimits);
        $governor->expects('acquire')->returns($lease);
        $governor->expects('leaseRefreshInterval')->returns(30);
        $this->app->instance(ConnectionGovernor::class, $governor);

        $manager = $this->app->make(SshManager::class);
        $driver = Double::for(Driver::class)->strict();
        $driver->expects('connect')->never();
        $manager->extend('swoole', fn () => $driver);

        try {
            $manager->to('node.internal')->connect();
            $this->fail('Expected the checkout to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testScopedPooledTimeoutIsRejectedBeforeConsultingTheGovernancePolicy(): void
    {
        $governor = Double::for(ConnectionGovernor::class)->strict();
        $governor->expects('resolveLimits')->never();
        $this->app->instance(ConnectionGovernor::class, $governor);

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('Per-connection connect and authentication timeouts require a fresh SSH connection.');
        $this->app->make(SshManager::class)->to('node.internal')->pooled()->authTimeout(1)->session(fn () => $this->fail('Unexpected checkout.'));
    }

    public function testConnectReturnsSessionHandle(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $session = $this->app->make(SshManager::class)->to('node.internal')->connect();

        $this->assertInstanceOf(Session::class, $session);
        $this->assertTrue($session->run('uptime')->successful());

        $session->disconnect();

        $this->assertSame(['uptime'], $connection->commands);
        $this->assertSame(1, $connection->disconnects);
    }

    /**
     * Assert SSH targets reject empty and control-character hosts.
     */
    #[DataProvider('invalidHostProvider')]
    public function testInvalidHostsAreRejected(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(SshManager::class)->to($host);
    }

    /**
     * Provide invalid SSH hosts.
     */
    public static function invalidHostProvider(): array
    {
        return [
            'empty' => [''],
            'null byte' => ["node\0internal"],
            'line feed' => ["node\ninternal"],
            'delete' => ["node\x7Finternal"],
        ];
    }

    /**
     * Assert SSH ports stay inside the protocol range.
     */
    #[DataProvider('invalidPortProvider')]
    public function testInvalidPortsAreRejected(int $port): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(SshManager::class)->to('node.internal')->port($port);
    }

    /**
     * Provide invalid SSH ports.
     */
    public static function invalidPortProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'above maximum' => [65536],
        ];
    }

    /**
     * Assert establishment timeouts retain fractional precision.
     */
    public function testEstablishmentTimeoutsAcceptPositiveFiniteFloats(): void
    {
        $connection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->connectTimeout(0.25)
            ->authTimeout(0.5);

        $this->assertSame(0.25, $connection->getConnectTimeout());
        $this->assertSame(0.5, $connection->getAuthTimeout());
    }

    /**
     * Assert establishment timeouts reject non-positive and non-finite values.
     */
    #[DataProvider('invalidEstablishmentTimeoutProvider')]
    public function testInvalidEstablishmentTimeoutsAreRejected(string $method, float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(SshManager::class)->to('node.internal')->{$method}($timeout);
    }

    /**
     * Provide invalid establishment timeouts.
     */
    public static function invalidEstablishmentTimeoutProvider(): array
    {
        return [
            'zero connect timeout' => ['connectTimeout', 0.0],
            'negative authentication timeout' => ['authTimeout', -1.0],
            'infinite connect timeout' => ['connectTimeout', INF],
            'not-a-number authentication timeout' => ['authTimeout', NAN],
        ];
    }

    /**
     * Assert command and read timeouts must be positive.
     */
    #[DataProvider('invalidOperationTimeoutProvider')]
    public function testInvalidOperationTimeoutsAreRejected(string $method, int $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(SshManager::class)->to('node.internal')->{$method}($timeout);
    }

    /**
     * Provide invalid command and read timeouts.
     */
    public static function invalidOperationTimeoutProvider(): array
    {
        return [
            'zero command timeout' => ['timeout', 0],
            'negative read timeout' => ['readTimeout', -1],
        ];
    }

    /**
     * Assert source passphrases are consumed only while raw private keys are parsed.
     */
    public function testPrivateKeyPassphrasesAreNotRetainedAfterParsing(): void
    {
        $passphrase = 'source-passphrase';
        $sourceKey = EC::createKey('Ed25519');
        $privateKey = PrivateKey::fromString($sourceKey->toString('OpenSSH'));
        // One KDF round exercises encrypted parsing without spending
        // production-strength derivation time on a throwaway test fixture.
        $encryptedKey = $sourceKey
            ->withPassword($passphrase)
            ->toString('OpenSSH', ['rounds' => 1]);
        $manager = $this->app->make(SshManager::class);
        $pending = $manager->to('node.internal')->usingKey($encryptedKey, passphrase: $passphrase);
        $credential = $pending->credential();

        $this->assertInstanceOf(PrivateKeyCredential::class, $credential);
        $this->assertFalse((new ReflectionClass($credential))->hasProperty('passphrase'));
        $this->assertSame($privateKey->fingerprint()->sha256(), $credential->privateKey()->fingerprint()->sha256());
        $this->assertStringNotContainsString($passphrase, var_export($credential, true));

        foreach ([$manager->to('node.internal'), $manager->pool(['node.internal'])] as $builder) {
            try {
                $builder->usingKey($privateKey, passphrase: $passphrase);
                $this->fail('Expected a parsed private key with a passphrase to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Assert empty operation and pool identifiers are rejected.
     */
    public function testEmptyOperationAndPoolIdentifiersAreRejected(): void
    {
        foreach (['operationId', 'pooled'] as $method) {
            try {
                $this->app->make(SshManager::class)->to('node.internal')->{$method}('');
                $this->fail("Expected {$method} to reject an empty identifier.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Assert explicit transfer concurrency must be positive.
     */
    public function testInvalidTransferConcurrencyIsRejected(): void
    {
        $connection = $this->app->make(SshManager::class)->to('node.internal');
        $operations = [
            fn () => $connection->uploadDirectory('/local', '/remote', concurrency: 0),
            fn () => $connection->sync('/local', '/remote', concurrency: 0),
            fn () => $connection->uploadMany([], '/remote', concurrency: 0),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected transfer concurrency validation to fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Assert session callback disconnects in finally.
     */
    public function testSessionDisconnectsInFinally(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $result = $this->app->make(SshManager::class)->to('node.internal')->session(
            fn (Session $session) => $session->run('uptime')
        );

        $this->assertTrue($result->successful());
        $this->assertSame(['uptime'], $connection->commands);
        $this->assertSame(1, $connection->disconnects);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSessionPreservesCallbackFailureWhenDisconnectAlsoFails(bool $canceled): void
    {
        $primaryFailure = new RuntimeException('callback failed');
        $connection = new PendingConnectionFailingCleanupConnection;
        if ($canceled) {
            $connection->disconnectFailure = new RuntimeException('Disconnect cleanup failed.', previous: new CanceledException('Canceled.'));
        }
        $expected = $canceled ? $connection->disconnectFailure : $primaryFailure;
        $this->fakeDriver($connection);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->session(
                fn () => throw $primaryFailure,
            );
            $this->fail('Expected the session callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expected, $exception);
        }

        $this->assertSame(1, $connection->disconnects);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOneOffOperationPreservesCommandFailureWhenDisconnectAlsoFails(bool $canceled): void
    {
        $primaryFailure = new RuntimeException('command failed');
        $connection = new PendingConnectionFailingCleanupConnection(runFailure: $primaryFailure);
        if ($canceled) {
            $connection->disconnectFailure = new RuntimeException('Disconnect cleanup failed.', previous: new CanceledException('Canceled.'));
        }
        $expected = $canceled ? $connection->disconnectFailure : $primaryFailure;
        $this->fakeDriver($connection);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->run('uptime');
            $this->fail('Expected the command to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expected, $exception);
        }

        $this->assertSame(1, $connection->disconnects);
    }

    /**
     * Assert one-off commands can stream output without retaining it.
     */
    public function testRunCanStreamWithoutCapturingOutput(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);
        $received = [];

        $result = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->run(
                'uptime',
                function (StreamType $stream, string $chunk) use (&$received): void {
                    $received[] = [$stream, $chunk];
                },
                capture: false,
            );

        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertSame([
            [StreamType::Stdout, 'stdout'],
            [StreamType::Stderr, 'stderr'],
        ], $received);
        $this->assertSame([false], $connection->captures);
    }

    /**
     * Assert async success is published only after cleanup and always unregisters.
     */
    public function testRunAsyncReportsDisconnectFailureAndStillUnregisters(): void
    {
        $connection = new PendingConnectionFailingCleanupConnection;
        $this->fakeDriver($connection);
        $registry = new PendingConnectionTrackingCancellationRegistry;
        $this->app->instance(CancellationRegistry::class, $registry);

        $operation = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->group('runbook:1')
            ->runAsync('uptime');

        try {
            $operation->wait();
            $this->fail('Expected async cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($connection->disconnectFailure, $exception);
        }

        $this->assertSame(1, $connection->disconnects);
        $this->assertSame(1, $registry->unregisters);
    }

    /**
     * Assert async handles, events, and command execution share one explicit identity.
     */
    public function testRunAsyncPreservesIdentityAndStreamsWithoutCapture(): void
    {
        $event = null;
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->with(Argument::not(CommandExecuted::class))->returns(false);
        $events->expects('hasListeners')->with(CommandExecuted::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $connection = new PendingConnectionEventConnection($events);
        $this->fakeDriver($connection);
        $received = [];

        $operation = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->operationId('explicit-operation')
            ->runAsync(
                'uptime',
                function (StreamType $stream, string $chunk) use (&$received): void {
                    $received[] = [$stream, $chunk];
                },
                capture: false,
            );
        $result = $operation->wait();

        $this->assertSame('explicit-operation', $operation->id());
        $this->assertSame([$operation->id()], $connection->operationIds);
        $this->assertSame([false], $connection->captures);
        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertSame([
            [StreamType::Stdout, 'stdout'],
            [StreamType::Stderr, 'stderr'],
        ], $received);
        $this->assertInstanceOf(CommandExecuted::class, $event);
        $this->assertSame($operation->id(), $event->operationId);
        $this->assertNull($event->stdout);
        $this->assertNull($event->stderr);
    }

    /**
     * Assert generated async operation identifiers are unique and reach the command context unchanged.
     */
    public function testRunAsyncGeneratesOneUniqueIdentityPerClone(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);
        $pending = $this->app->make(SshManager::class)->to('node.internal');

        $first = $pending->runAsync('first');
        $first->wait();
        $second = $pending->runAsync('second');
        $second->wait();

        $this->assertNotSame($first->id(), $second->id());
        $this->assertSame([$first->id(), $second->id()], $connection->operationIds);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalAcquisitionPreservesPrimaryFailureWhenDisconnectAlsoFails(bool $canceled): void
    {
        $primaryFailure = new RuntimeException('terminal failed');
        $connection = new PendingConnectionFailingCleanupConnection(terminalFailure: $primaryFailure);
        if ($canceled) {
            $connection->disconnectFailure = new RuntimeException('Disconnect cleanup failed.', previous: new CanceledException('Canceled.'));
        }
        $expected = $canceled ? $connection->disconnectFailure : $primaryFailure;
        $this->fakeDriver($connection);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->terminal();
            $this->fail('Expected terminal acquisition to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expected, $exception);
        }

        $this->assertSame(1, $connection->disconnects);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTunnelAcquisitionPreservesPrimaryFailureWhenDisconnectAlsoFails(bool $canceled): void
    {
        $primaryFailure = new RuntimeException('tunnel failed');
        $connection = new PendingConnectionFailingCleanupConnection(tunnelFailure: $primaryFailure);
        if ($canceled) {
            $connection->disconnectFailure = new RuntimeException('Disconnect cleanup failed.', previous: new CanceledException('Canceled.'));
        }
        $expected = $canceled ? $connection->disconnectFailure : $primaryFailure;
        $this->fakeDriver($connection);

        try {
            $this->app->make(SshManager::class)->to('node.internal')->tunnel('127.0.0.1', 5432);
            $this->fail('Expected tunnel acquisition to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expected, $exception);
        }

        $this->assertSame(1, $connection->disconnects);
    }

    /**
     * Assert nested scoped sessions reuse the coroutine-pinned session.
     */
    public function testNestedSessionsReusePinnedConnection(): void
    {
        $connections = [];
        $this->app->make(SshManager::class)->extend(
            'swoole',
            function () use (&$connections) {
                return new PendingConnectionFanOutDriver($connections);
            },
        );

        $pendingConnection = $this->app->make(SshManager::class)->to('node.internal');

        $pendingConnection->session(function (Session $session) use ($pendingConnection): void {
            $session->run('first');

            $pendingConnection->session(function (Session $nestedSession) use ($session): void {
                $this->assertSame($session, $nestedSession);

                $nestedSession->run('second');
            });
        });

        $this->assertCount(1, $connections);
        $this->assertSame(['first', 'second'], $connections[0]->commands);
        $this->assertSame(1, $connections[0]->disconnects);
    }

    /**
     * Assert sessions cannot be shared into parallel branches.
     */
    public function testSessionCannotBeSharedAcrossCoroutines(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $this->app->make(SshManager::class)->to('node.internal')->session(function (Session $session) use ($connection): void {
            [$exceptionClass] = parallel([
                function () use ($session): ?string {
                    try {
                        $session->run('shared');

                        return null;
                    } catch (Throwable $exception) {
                        return $exception::class;
                    }
                },
            ]);

            $this->assertSame(SshException::class, $exceptionClass);
            $this->assertSame([], $connection->commands);
        });
    }

    /**
     * Assert session disconnect cannot cross coroutine boundaries.
     */
    public function testSessionCannotBeDisconnectedAcrossCoroutines(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $this->app->make(SshManager::class)->to('node.internal')->session(function (Session $session) use ($connection): void {
            [$exceptionClass] = parallel([
                function () use ($session): ?string {
                    try {
                        $session->disconnect();

                        return null;
                    } catch (Throwable $exception) {
                        return $exception::class;
                    }
                },
            ]);

            $this->assertSame(SshException::class, $exceptionClass);
            $this->assertSame(0, $connection->disconnects);
        });
    }

    public function testRunAsyncUnregistersAndPublishesStartupFailure(): void
    {
        $registry = new PendingConnectionTrackingCancellationRegistry;
        $this->app->instance(CancellationRegistry::class, $registry);
        $cancellation = new CanceledException('startup canceled');
        Coroutine::afterCreated(static fn () => throw $cancellation);

        $operation = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->group('runbook:1')
            ->runAsync('uptime');

        $this->assertSame(1, $registry->unregisters);

        try {
            $operation->wait();
            $this->fail('Expected the child to fail during startup.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cancellation, $exception->getPrevious());
            $this->assertFalse(Coroutine::causedByCancellation($exception));
        }
    }

    /**
     * Assert async cancellation lets the owner coroutine disconnect the session.
     */
    public function testRunAsyncCancellationDisconnectsFromOwnerCoroutine(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);
        $cancellingCoroutineId = EngineCoroutine::id();

        $operation = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->group('runbook:1')
            ->runAsync('block');

        $this->assertSame(['block'], $connection->commands);
        $this->app->make(SshManager::class)->cancelLocalGroup('runbook:1');

        $this->expectException(OperationCancelledException::class);

        try {
            $operation->wait();
        } finally {
            $this->assertSame(1, $connection->disconnects);
            $this->assertNotSame($cancellingCoroutineId, $connection->disconnectCoroutineIds[0] ?? null);
        }
    }

    /**
     * Assert one-off transfers disconnect in finally.
     */
    public function testOneOffTransfersDisconnectInFinally(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $bytes = $this->app->make(SshManager::class)->to('node.internal')->upload('/local/app.txt', '/remote/app.txt');

        $this->assertSame(12, $bytes);
        $this->assertSame([['/local/app.txt', '/remote/app.txt']], $connection->uploads);
        $this->assertSame(1, $connection->disconnects);
    }

    /**
     * Assert one-off operations rate-gate before holding concurrency.
     */
    public function testOneOffOperationsGateRateBeforeAcquiringConcurrency(): void
    {
        $order = [];
        $connection = new PendingConnectionOrderingConnection($order);
        $this->fakeDriver($connection);
        $this->app->instance(ConnectionGovernor::class, new PendingConnectionOrderingGovernor($order));

        $this->app->make(SshManager::class)->to('node.internal')->run('uptime');

        $this->assertSame(['rate', 'acquire', 'command'], $order);
    }

    /**
     * Assert held sessions acquire once and rate-gate each operation.
     */
    public function testHeldSessionsAcquireOnceAndGateEachOperation(): void
    {
        $order = [];
        $connection = new PendingConnectionOrderingConnection($order);
        $this->fakeDriver($connection);
        $this->app->instance(ConnectionGovernor::class, new PendingConnectionOrderingGovernor($order));

        $this->app->make(SshManager::class)->to('node.internal')->session(function (Session $session): void {
            $session->run('first');
            $session->run('second');
        });

        $this->assertSame(['acquire', 'rate', 'command', 'rate', 'command'], $order);
    }

    /**
     * Assert opening a held session does not consume a rate token.
     */
    public function testConnectAcquiresWithoutConsumingRateToken(): void
    {
        $order = [];
        $connection = new PendingConnectionOrderingConnection($order);
        $this->fakeDriver($connection);
        $governor = new PendingConnectionOrderingGovernor($order);
        $this->app->instance(ConnectionGovernor::class, $governor);

        $session = $this->app->make(SshManager::class)->to('node.internal')->connect();
        $session->disconnect();

        $this->assertSame(['acquire'], $order);
        $this->assertSame(0, $governor->refreshIntervalReads);
    }

    /**
     * Assert long one-off commands with no leases do not read heartbeat config.
     */
    public function testLongOneOffOperationWithNoLeasesDoesNotReadHeartbeatConfig(): void
    {
        $order = [];
        $connection = new PendingConnectionOrderingConnection($order);
        $this->fakeDriver($connection);
        $governor = new PendingConnectionOrderingGovernor($order);
        $this->app->instance(ConnectionGovernor::class, $governor);

        $this->app->make(SshManager::class)->to('node.internal')->timeout(999)->run('uptime');

        $this->assertSame(['rate', 'acquire', 'command'], $order);
        $this->assertSame(0, $governor->refreshIntervalReads);
    }

    /**
     * Assert held leases start and stop a heartbeat refresher.
     */
    public function testHeldLeaseStartsAndStopsHeartbeatRefresher(): void
    {
        $order = [];
        $lease = new PendingConnectionRefreshableLease;
        $connection = new PendingConnectionOrderingConnection($order);
        $this->fakeDriver($connection);
        $governor = new PendingConnectionOrderingGovernor($order, $lease);
        $this->app->instance(ConnectionGovernor::class, $governor);

        $session = $this->app->make(SshManager::class)->to('node.internal')->connect();
        $session->disconnect();

        $this->assertSame(['acquire'], $order);
        $this->assertSame(1, $governor->refreshIntervalReads);
        $this->assertSame(0, $lease->refreshAttempts);
    }

    /**
     * Assert uploadMany fans out over separate sessions.
     */
    public function testUploadManyUsesSeparateConnections(): void
    {
        $connections = [];
        $this->app->make(SshManager::class)->extend(
            'swoole',
            function () use (&$connections) {
                return new PendingConnectionFanOutDriver($connections);
            },
        );

        $results = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->uploadMany(['/tmp/one.txt', '/tmp/two.txt'], '/remote', concurrency: 2);

        $this->assertSame([12, 12], array_values($results));
        $this->assertCount(2, $connections);
        $this->assertNotSame($connections[0], $connections[1]);
    }

    /**
     * Assert cloning preserves explicit operation ids and regenerates implicit ids.
     */
    public function testClonePreservesOnlyExplicitOperationIds(): void
    {
        $manager = $this->app->make(SshManager::class);
        $generated = $manager->to('node.internal');
        $generatedId = $generated->getOperationId();
        $generatedClone = clone $generated;
        $explicit = $manager->to('node.internal')->operationId('explicit-id');
        $explicitClone = clone $explicit;

        $this->assertNotSame($generatedId, $generatedClone->getOperationId());
        $this->assertSame('explicit-id', $explicitClone->getOperationId());
    }

    /**
     * Assert top-level terminals release their dedicated session on close.
     */
    public function testTopLevelTerminalDisconnectsWhenClosed(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $terminal = $this->app->make(SshManager::class)->to('node.internal')->terminal();

        $this->assertInstanceOf(Terminal::class, $terminal);
        $this->assertSame(0, $connection->disconnects);

        $terminal->close();

        $this->assertSame(1, $connection->disconnects);
    }

    /**
     * Assert top-level tunnels release their dedicated session on close.
     */
    public function testTopLevelTunnelDisconnectsWhenClosed(): void
    {
        $connection = new PendingConnectionTestConnection;
        $this->fakeDriver($connection);

        $tunnel = $this->app->make(SshManager::class)->to('node.internal')->tunnel('127.0.0.1', 5432);

        $this->assertInstanceOf(Tunnel::class, $tunnel);
        $this->assertSame(0, $connection->disconnects);

        $tunnel->close();

        $this->assertSame(1, $connection->disconnects);
    }

    /**
     * Register a fake SSH driver.
     */
    protected function fakeDriver(Connection $connection): void
    {
        $this->app->make(SshManager::class)->extend(
            'swoole',
            fn () => new PendingConnectionTestDriver($connection),
        );
    }
}

class PendingConnectionTestDriver implements Driver
{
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

class PendingConnectionTestConnection extends Connection
{
    /**
     * Commands run on the fake connection.
     *
     * @var array<int, string>
     */
    public array $commands = [];

    /**
     * Operation ids received by fake commands.
     *
     * @var array<int, string>
     */
    public array $operationIds = [];

    /**
     * Capture modes received by fake commands.
     *
     * @var array<int, bool>
     */
    public array $captures = [];

    /**
     * Number of disconnect calls.
     */
    public int $disconnects = 0;

    /**
     * Coroutine ids that disconnected the fake connection.
     *
     * @var array<int, int>
     */
    public array $disconnectCoroutineIds = [];

    /**
     * Uploads run on the fake connection.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    public array $uploads = [];

    /**
     * Run a command on the fake connection.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->commands[] = $command;
        $this->operationIds[] = $context->operationId;
        $this->captures[] = $capture;

        if ($output !== null) {
            $output(StreamType::Stdout, 'stdout');
            $output(StreamType::Stderr, 'stderr');
        }

        if ($command === 'block') {
            while (true) {
                usleep(1000);
            }
        }

        return $capture
            ? CommandResult::success('stdout', 'stderr', $command)
            : CommandResult::success(command: $command);
    }

    /**
     * Disconnect the fake connection.
     */
    public function disconnect(): void
    {
        ++$this->disconnects;
        $this->disconnectCoroutineIds[] = EngineCoroutine::id();
    }

    /**
     * Upload a fake local file.
     */
    public function upload(
        OperationContext $context,
        string $localPath,
        string $remotePath,
        bool $sudo = false,
        ?int $mode = null,
        ?string $owner = null,
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
    ): int {
        $this->uploads[] = [$localPath, $remotePath];

        return 12;
    }

    /**
     * Open a fake terminal.
     */
    public function terminal(OperationContext $context, string $term = 'xterm-256color', int $width = 80, int $height = 25, ?array $environment = null): Terminal
    {
        return new Terminal(fopen('php://temp', 'r+'));
    }

    /**
     * Open a fake tunnel.
     */
    public function tunnel(OperationContext $context, string $host, int $port): Tunnel
    {
        return new Tunnel(fopen('php://temp', 'r+'), $host, $port);
    }
}

class PendingConnectionFailingCleanupConnection extends PendingConnectionTestConnection
{
    public RuntimeException $disconnectFailure;

    public function __construct(
        protected ?RuntimeException $runFailure = null,
        protected ?RuntimeException $terminalFailure = null,
        protected ?RuntimeException $tunnelFailure = null,
    ) {
        $this->disconnectFailure = new RuntimeException('disconnect failed');
    }

    /**
     * Run a test command or report its configured failure.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        if ($this->runFailure !== null) {
            throw $this->runFailure;
        }

        return parent::run($context, $command, $output, $input, $pty, $capture);
    }

    /**
     * Report the configured disconnect failure.
     */
    public function disconnect(): void
    {
        ++$this->disconnects;

        throw $this->disconnectFailure;
    }

    /**
     * Open a test terminal or report its configured failure.
     */
    public function terminal(OperationContext $context, string $term = 'xterm-256color', int $width = 80, int $height = 25, ?array $environment = null): Terminal
    {
        if ($this->terminalFailure !== null) {
            throw $this->terminalFailure;
        }

        return parent::terminal($context, $term, $width, $height, $environment);
    }

    /**
     * Open a test tunnel or report its configured failure.
     */
    public function tunnel(OperationContext $context, string $host, int $port): Tunnel
    {
        if ($this->tunnelFailure !== null) {
            throw $this->tunnelFailure;
        }

        return parent::tunnel($context, $host, $port);
    }
}

class PendingConnectionTrackingCancellationRegistry extends CancellationRegistry
{
    public int $unregisters = 0;

    /**
     * Record operation removal from the registry.
     */
    public function unregister(AsyncOperation $operation): void
    {
        ++$this->unregisters;

        parent::unregister($operation);
    }
}

class PendingConnectionOrderingConnection extends PendingConnectionTestConnection
{
    /**
     * @param array<int, string> $order
     */
    public function __construct(
        protected array &$order,
    ) {
    }

    /**
     * Run a command on the fake connection.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->order[] = 'command';

        return parent::run($context, $command, $output, $input, $pty, $capture);
    }
}

class PendingConnectionEventConnection extends Connection
{
    /**
     * @var array<int, string>
     */
    public array $operationIds = [];

    /**
     * @var array<int, bool>
     */
    public array $captures = [];

    public function __construct(Dispatcher $events)
    {
        parent::__construct(session: true, captureOutputInEvents: true, events: $events);
    }

    /**
     * Return a successful command with optional capture.
     */
    protected function runCommand(
        OperationContext $context,
        string $command,
        ?callable $output,
        SudoInput|string|null $input,
        bool $pty,
        bool $capture = true,
    ): CommandResult {
        $this->operationIds[] = $context->operationId;
        $this->captures[] = $capture;
        if ($output !== null) {
            $output(StreamType::Stdout, 'stdout');
            $output(StreamType::Stderr, 'stderr');
        }

        return $capture
            ? CommandResult::success('stdout', 'stderr', $command)
            : CommandResult::success(command: $command);
    }

    /**
     * Disconnect the fake connection.
     */
    public function disconnect(): void
    {
    }
}

class PendingConnectionOrderingGovernor extends ConnectionGovernor
{
    public int $refreshIntervalReads = 0;

    /**
     * @param array<int, string> $order
     */
    public function __construct(
        protected array &$order,
        protected ?PendingConnectionRefreshableLease $lease = null,
    ) {
    }

    /**
     * Acquire a fake concurrency lease.
     */
    public function acquire(PendingConnection $connection, ?GovernanceLimits $limits = null): ConnectionLease
    {
        $this->order[] = 'acquire';

        if ($this->lease !== null) {
            return new ConnectionLease([$this->lease]);
        }

        return ConnectionLease::empty();
    }

    /**
     * Gate one fake operation.
     */
    public function gateRate(?string $group, GovernanceLimits $limits): void
    {
        $this->order[] = 'rate';
    }

    /**
     * Resolve empty fake limits.
     */
    public function resolveLimits(PendingConnection $connection): GovernanceLimits
    {
        return new GovernanceLimits;
    }

    /**
     * Return a fake heartbeat interval.
     */
    public function leaseRefreshInterval(): int
    {
        ++$this->refreshIntervalReads;

        return 30;
    }
}

class PendingConnectionRefreshableLease implements RefreshableLease
{
    public int $refreshAttempts = 0;

    /**
     * Release the fake lease.
     */
    public function release(): bool
    {
        return true;
    }

    /**
     * Get the fake owner.
     */
    public function owner(): string
    {
        return 'owner';
    }

    /**
     * Refresh the fake lease.
     */
    public function refresh(?int $seconds = null): bool
    {
        ++$this->refreshAttempts;

        return false;
    }

    /**
     * Get the fake remaining lifetime.
     */
    public function getRemainingLifetime(): ?float
    {
        return 60.0;
    }
}

class PendingConnectionFanOutDriver implements Driver
{
    /**
     * @param array<int, PendingConnectionTestConnection> $connections
     */
    public function __construct(
        protected array &$connections,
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
        $connection = new PendingConnectionTestConnection;
        $this->connections[] = $connection;

        return $connection;
    }
}
