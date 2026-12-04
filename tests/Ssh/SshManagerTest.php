<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Drivers\SwooleDriver;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\SshDriver;
use Hypervel\Ssh\SshManager;
use Hypervel\Testbench\Attributes\WithConfig;
use InvalidArgumentException;
use ReflectionMethod;

class SshManagerTest extends TestCase
{
    /**
     * Assert enum driver values resolve through the manager.
     */
    public function testDriverAcceptsSshDriverEnum(): void
    {
        $manager = $this->app->make(SshManager::class);

        $this->assertInstanceOf(SwooleDriver::class, $manager->driver(SshDriver::Swoole));
    }

    /**
     * Assert string targets create pending connections.
     */
    public function testToAcceptsStringTarget(): void
    {
        $pendingConnection = $this->app->make(SshManager::class)->to('node.example.test');

        $this->assertSame('node.example.test', $pendingConnection->host());
        $this->assertSame(22, $pendingConnection->getPort());
        $this->assertNull($pendingConnection->username());
        $this->assertNull($pendingConnection->credential());
        $this->assertNull($pendingConnection->hostKeyFingerprint());
        $this->assertNull($pendingConnection->hostKeyPolicy());
        $this->assertNull($pendingConnection->getGroup());
    }

    /**
     * Assert target objects seed pending connection state.
     */
    public function testToAcceptsSshTargetObject(): void
    {
        $fingerprint = HostKeyFingerprint::fromSha256('abc123');
        $target = new SshManagerTestTarget($fingerprint);

        $pendingConnection = $this->app->make(SshManager::class)->to($target);

        $this->assertSame('node.internal', $pendingConnection->host());
        $this->assertSame(2222, $pendingConnection->getPort());
        $this->assertSame('deploy', $pendingConnection->username());
        $this->assertNull($pendingConnection->credential());
        $this->assertSame($fingerprint, $pendingConnection->hostKeyFingerprint());
    }

    /**
     * Assert fluent host-key and audit metadata are stored per pending connection.
     */
    public function testPendingConnectionStoresHostKeyAndAuditMetadata(): void
    {
        $pendingConnection = $this->app->make(SshManager::class)
            ->to('node.internal')
            ->as('deploy')
            ->port(2222)
            ->group('tenant:1')
            ->operationId('operation-1')
            ->correlationId('runbook-1')
            ->verifyFingerprint('abc123');

        $this->assertSame(HostKeyPolicy::Strict, $pendingConnection->hostKeyPolicy());
        $this->assertSame('tenant:1', $pendingConnection->getGroup());
        $this->assertSame('operation-1', $pendingConnection->getOperationId());
        $this->assertSame('runbook-1', $pendingConnection->getCorrelationId());
        $this->assertSame([
            'host' => 'node.internal',
            'port' => 2222,
            'username' => 'deploy',
            'group' => 'tenant:1',
        ], $pendingConnection->targetIdentity()->toArray());
    }

    /**
     * Assert usingAgent is a no-argument process-agent marker.
     */
    public function testUsingAgentTakesNoSocketArgument(): void
    {
        $pendingConnection = $this->app->make(SshManager::class)->to('node.internal')->usingAgent();

        $this->assertInstanceOf(AgentCredential::class, $pendingConnection->credential());
        $this->assertSame(0, (new ReflectionMethod($pendingConnection, 'usingAgent'))->getNumberOfParameters());
    }

    /**
     * Assert concurrency defaults are read from config.
     */
    #[WithConfig('ssh.transfers.default_concurrency', 7)]
    #[WithConfig('ssh.transfers.buffer_size', 8192)]
    #[WithConfig('ssh.governance.fanout_concurrency', 13)]
    public function testConcurrencyDefaultsAreReadFromConfig(): void
    {
        $manager = $this->app->make(SshManager::class);

        $this->assertSame(7, $manager->defaultTransferConcurrency());
        $this->assertSame(8192, $manager->transferBufferSize());
        $this->assertSame(13, $manager->defaultFanOutConcurrency());
    }

    /**
     * Assert declared SSH config keys do not have drifting call-site defaults.
     */
    public function testMissingDeclaredConfigFailsAtTheTypedGetter(): void
    {
        $this->app->make('config')->set('ssh.transfers', [
            'default_concurrency' => 4,
            'remote_temp_dir' => '/tmp',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Configuration value for key [ssh.transfers.buffer_size]');

        $this->app->make(SshManager::class)->transferBufferSize();
    }
}

class SshManagerTestTarget implements SshTarget
{
    public function __construct(
        protected HostKeyFingerprint $fingerprint,
    ) {
    }

    /**
     * Get the SSH host.
     */
    public function sshHost(): string
    {
        return 'node.internal';
    }

    /**
     * Get the SSH port.
     */
    public function sshPort(): int
    {
        return 2222;
    }

    /**
     * Get the SSH username.
     */
    public function sshUsername(): ?string
    {
        return 'deploy';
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
        return $this->fingerprint;
    }
}
