<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\HostKey;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\Connectors\ConnectedSession;
use Hypervel\Ssh\Connectors\Connector;
use Hypervel\Ssh\Contracts\KnownHostRepository;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Doctor;
use Hypervel\Ssh\Drivers\SwooleDriver;
use Hypervel\Ssh\Events\HostKeyMismatched;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\HostKey\HostKeyMismatchException;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

class HostKeyTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert host-key policy values round-trip to config strings.
     */
    public function testHostKeyPolicyValues(): void
    {
        $this->assertSame('strict', HostKeyPolicy::Strict->value);
        $this->assertSame('accept-new', HostKeyPolicy::AcceptNew->value);
        $this->assertSame('none', HostKeyPolicy::None->value);
        $this->assertSame(HostKeyPolicy::AcceptNew, HostKeyPolicy::tryFrom('accept-new'));
    }

    /**
     * Assert mismatch exceptions carry expected and actual fingerprints.
     */
    public function testMismatchExceptionCarriesFingerprintContext(): void
    {
        $expected = HostKeyFingerprint::fromSha256('expected');
        $actual = HostKeyFingerprint::fromSha256('actual');
        $exception = new HostKeyMismatchException(
            host: 'node.example.test',
            port: 22,
            username: 'deploy',
            expected: $expected,
            actual: $actual,
            keyType: HostKeyType::Ed25519,
        );

        $this->assertSame('node.example.test', $exception->host());
        $this->assertSame(22, $exception->port());
        $this->assertSame('deploy', $exception->username());
        $this->assertSame($expected, $exception->expected());
        $this->assertSame($actual, $exception->actual());
        $this->assertSame(HostKeyType::Ed25519, $exception->keyType());
    }

    /**
     * Assert accept-new stores a first-seen host key.
     */
    public function testAcceptNewStoresFirstSeenHostKey(): void
    {
        $repository = new HostKeyTestRepository;
        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
            knownHosts: $repository,
        );

        $connection = (new PendingConnection(new HostKeyTestManager, 'node.internal'))->acceptNewHostKeys();

        $driver->verify($connection);

        $this->assertTrue($repository->stored?->equals(HostKeyFingerprint::fromSha256('actual')));
        $this->assertSame(1, $repository->stores);
    }

    /**
     * Assert accept-new requires persistent known-host storage.
     */
    public function testAcceptNewRequiresKnownHostRepository(): void
    {
        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
        );

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Accept-new host-key verification requires a persistent known-host repository for [node.internal:22].');

        $driver->verify((new PendingConnection(new HostKeyTestManager, 'node.internal'))->acceptNewHostKeys());
    }

    /**
     * Assert accept-new accepts a matching stored host key without rewriting it.
     */
    public function testAcceptNewAcceptsMatchingStoredHostKey(): void
    {
        $repository = new HostKeyTestRepository(HostKeyFingerprint::fromSha256('actual'));
        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
            knownHosts: $repository,
        );

        $driver->verify((new PendingConnection(new HostKeyTestManager, 'node.internal'))->acceptNewHostKeys());

        $this->assertSame(0, $repository->stores);
    }

    /**
     * Assert accept-new rejects a changed stored host key.
     */
    public function testAcceptNewRejectsChangedStoredHostKey(): void
    {
        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
            knownHosts: new HostKeyTestRepository(HostKeyFingerprint::fromSha256('expected')),
        );

        $this->expectException(HostKeyMismatchException::class);

        $driver->verify((new PendingConnection(new HostKeyTestManager, 'node.internal'))->acceptNewHostKeys());
    }

    /**
     * Assert strict policy rejects mismatched host keys.
     */
    public function testStrictPolicyRejectsMismatchedHostKey(): void
    {
        $repository = new HostKeyTestRepository(HostKeyFingerprint::fromSha256('expected'));
        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'strict']]]),
            knownHosts: $repository,
        );

        $this->expectException(HostKeyMismatchException::class);

        $driver->verify(new PendingConnection(new HostKeyTestManager, 'node.internal'));
    }

    /**
     * Assert pinned fingerprints do not require known-host storage.
     */
    public function testPinnedFingerprintDoesNotRequireKnownHostRepository(): void
    {
        $this->expectNotToPerformAssertions();

        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
        );

        $driver->verify(
            (new PendingConnection(new HostKeyTestManager, 'node.internal'))
                ->verifyFingerprint(HostKeyFingerprint::fromSha256('actual'))
        );
    }

    /**
     * Assert disabled verification does not require known-host storage.
     */
    public function testDisabledVerificationDoesNotRequireKnownHostRepository(): void
    {
        $this->expectNotToPerformAssertions();

        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
        );

        $driver->verify(
            (new PendingConnection(new HostKeyTestManager, 'node.internal'))
                ->withoutHostKeyVerification()
        );
    }

    /**
     * Assert custom host-key verifiers can accept a host key.
     */
    public function testCustomHostKeyVerifierCanAcceptHostKey(): void
    {
        $expected = HostKeyFingerprint::fromSha256('actual');
        $driver = new HostKeyDriverHarness(
            actual: $expected,
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'strict']]]),
        );
        $connection = (new PendingConnection(new HostKeyTestManager, 'node.internal'))
            ->verifyHostKeyUsing(function (HostKeyFingerprint $actual) use (&$verified, $expected): bool {
                $verified = $actual;

                return $actual->equals($expected);
            });

        $driver->verify($connection);

        $this->assertSame($expected, $verified);
    }

    /**
     * Assert custom host-key verifiers can reject a host key.
     */
    public function testCustomHostKeyVerifierCanRejectHostKey(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(HostKeyMismatched::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));

        $driver = new HostKeyDriverHarness(
            actual: HostKeyFingerprint::fromSha256('actual'),
            keyType: HostKeyType::Ed25519,
            config: new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]),
            events: $dispatcher,
        );
        $connection = (new PendingConnection(new HostKeyTestManager, 'node.internal'))
            ->verifyHostKeyUsing(fn (): bool => false);

        try {
            $driver->verify($connection, new OperationContext('operation-2', 'correlation-2', 60, 30));
            $this->fail('The rejected host key was accepted.');
        } catch (ConnectionException) {
            $this->assertInstanceOf(HostKeyMismatched::class, $event);
            $this->assertSame('operation-2', $event->operationId);
            $this->assertSame('correlation-2', $event->correlationId);
            $this->assertNull($event->expected);
            $this->assertTrue($event->actual->equals(HostKeyFingerprint::fromSha256('actual')));
            $this->assertSame(HostKeyType::Ed25519, $event->keyType);
        }
    }

    /**
     * Assert failed verification cleans up connected sessions before rethrowing.
     */
    public function testConnectCleansUpConnectedSessionWhenHostKeyVerificationFails(): void
    {
        $connector = new HostKeyCleanupConnector;
        $driver = new HostKeyCleanupDriverHarness($connector);
        $connection = (new PendingConnection(new HostKeyTestManager, 'node.internal'))
            ->verifyHostKeyUsing(fn (): bool => false);

        try {
            $driver->connect($connection, $this->context(), connectTimeout: 10.0);
        } catch (ConnectionException) {
            $this->assertSame(1, $connector->cleanups);

            return;
        }

        $this->fail('Expected host-key verification to fail.');
    }

    /**
     * Create a logical operation context for host-key tests.
     */
    protected function context(): OperationContext
    {
        return new OperationContext('operation-id', null, 60, 30);
    }
}

class HostKeyDriverHarness extends SwooleDriver
{
    public function __construct(
        protected HostKeyFingerprint $actual,
        Repository $config,
        protected ?HostKeyType $keyType = null,
        ?Dispatcher $events = null,
        ?KnownHostRepository $knownHosts = null,
    ) {
        parent::__construct(new Doctor, $config, new Deadline, $events, $knownHosts);
    }

    /**
     * Verify a pending connection's host key.
     */
    public function verify(PendingConnection $connection, ?OperationContext $context = null): void
    {
        $this->verifyHostKey($connection, $context ?? new OperationContext('operation-id', null, 60, 30), true);
    }

    /**
     * Return the configured fake host-key fingerprint.
     */
    protected function hostKeyFingerprint(mixed $session): HostKeyFingerprint
    {
        return $this->actual;
    }

    /**
     * Return the configured fake host-key type.
     */
    protected function hostKeyType(mixed $session): ?HostKeyType
    {
        return $this->keyType;
    }
}

class HostKeyTestRepository implements KnownHostRepository
{
    public ?HostKeyFingerprint $stored = null;

    public int $stores = 0;

    public function __construct(?HostKeyFingerprint $stored = null)
    {
        $this->stored = $stored;
    }

    /**
     * Find the stored host-key fingerprint for a target.
     */
    public function find(SshTarget $target): ?HostKeyFingerprint
    {
        return $this->stored;
    }

    /**
     * Store the host-key fingerprint for a target.
     */
    public function store(SshTarget $target, HostKeyFingerprint $fingerprint): void
    {
        ++$this->stores;
        $this->stored = $fingerprint;
    }

    /**
     * Forget the stored host-key fingerprint for a target.
     */
    public function forget(SshTarget $target): void
    {
        $this->stored = null;
    }
}

class HostKeyCleanupDriverHarness extends SwooleDriver
{
    public function __construct(
        protected HostKeyCleanupConnector $connector,
    ) {
        parent::__construct(new HostKeyReadyDoctor, new Repository(['ssh' => ['host_key' => ['policy' => 'accept-new']]]), new Deadline);
    }

    /**
     * Get the test connector.
     */
    protected function connectorFor(PendingConnection $connection): Connector
    {
        return $this->connector;
    }

    /**
     * Return a fake host-key fingerprint.
     */
    protected function hostKeyFingerprint(mixed $session): HostKeyFingerprint
    {
        return HostKeyFingerprint::fromSha256('actual');
    }

    /**
     * Return no fake host-key type.
     */
    protected function hostKeyType(mixed $session): ?HostKeyType
    {
        return null;
    }
}

class HostKeyCleanupConnector implements Connector
{
    public int $cleanups = 0;

    /**
     * Establish a fake connected session.
     */
    public function connect(PendingConnection $connection, OperationContext $context): ConnectedSession
    {
        return new ConnectedSession(true, [
            function (): void {
                ++$this->cleanups;
            },
        ]);
    }
}

class HostKeyReadyDoctor extends Doctor
{
    /**
     * Assert that the runtime has coroutine-safe SSH support.
     */
    public function assertReady(): void
    {
    }
}

class HostKeyTestManager extends \Hypervel\Ssh\SshManager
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
