<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Ssh\Contracts\KnownHostRepository;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Events\HostKeyAccepted;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;
use RuntimeException;

use function Hypervel\Coroutine\parallel;

class TenantIsolationTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    /**
     * Assert interleaved tenant credentials never cross.
     */
    public function testInterleavedTenantsUseTheirOwnCredentials(): void
    {
        $this->requireSecondTenantIdentity();

        [$first, $second] = parallel([
            fn () => $this->sshConnection()
                ->withoutHostKeyVerification()
                ->group('tenant:a')
                ->run('whoami')
                ->output(),
            fn () => $this->sshSecondTenantConnection()
                ->withoutHostKeyVerification()
                ->group('tenant:b')
                ->run('whoami')
                ->output(),
        ]);

        $this->assertSame($this->sshTestUsername(), trim($first));
        $this->assertSame($this->sshSecondTenantUsername(), trim($second));
    }

    /**
     * Assert pooled sessions stay inside the tenant boundary.
     */
    public function testPooledSessionsDoNotCrossTenantCredentials(): void
    {
        $this->requireSecondTenantIdentity();

        $first = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('tenant:a')
            ->pooled()
            ->run('whoami')
            ->output();

        $second = $this->sshSecondTenantConnection()
            ->withoutHostKeyVerification()
            ->group('tenant:b')
            ->pooled()
            ->run('whoami')
            ->output();

        $this->assertSame($this->sshTestUsername(), trim($first));
        $this->assertSame($this->sshSecondTenantUsername(), trim($second));
    }

    /**
     * Assert tenant trust records and lifecycle events retain their own identity.
     */
    public function testTenantTrustAndEventsRemainSeparated(): void
    {
        $this->requireSecondTenantIdentity();
        $repository = new TenantIsolationKnownHostRepository;
        $this->app->instance(KnownHostRepository::class, $repository);
        $this->sshManager()->poolManager()->purgeAll();
        $this->sshManager()->forgetDrivers();
        $accepted = [];
        $connected = [];
        $events = $this->app->make('events');
        $events->listen(HostKeyAccepted::class, function (HostKeyAccepted $event) use (&$accepted): void {
            $accepted[] = [$event->operationId, $event->target->username, $event->target->group];
        });
        $events->listen(SessionConnected::class, function (SessionConnected $event) use (&$connected): void {
            $connected[] = [$event->operationId, $event->target->username, $event->target->group];
        });

        [$first, $second] = parallel([
            fn () => $this->sshConnection()
                ->acceptNewHostKeys()
                ->group('tenant:a')
                ->operationId('tenant-a-operation')
                ->pooled()
                ->run('whoami')
                ->output(),
            fn () => $this->sshSecondTenantConnection()
                ->acceptNewHostKeys()
                ->group('tenant:b')
                ->operationId('tenant-b-operation')
                ->pooled()
                ->run('whoami')
                ->output(),
        ]);

        $this->assertSame($this->sshTestUsername(), trim($first));
        $this->assertSame($this->sshSecondTenantUsername(), trim($second));
        $this->assertEqualsCanonicalizing([
            $this->sshTestUsername(),
            $this->sshSecondTenantUsername(),
        ], array_keys($repository->fingerprintsByUsername));
        $this->assertEqualsCanonicalizing([
            ['tenant-a-operation', $this->sshTestUsername(), 'tenant:a'],
            ['tenant-b-operation', $this->sshSecondTenantUsername(), 'tenant:b'],
        ], $accepted);
        $this->assertEqualsCanonicalizing($accepted, $connected);
    }

    /**
     * Assert agent auth never mutates the process agent socket.
     */
    public function testAgentAuthDoesNotMutateSshAuthSock(): void
    {
        $originalSocket = getenv('SSH_AUTH_SOCK');

        $this->withSshAgent(function (string $agentSocket): void {
            [$during, $output] = parallel([
                function () {
                    usleep(5000);

                    return getenv('SSH_AUTH_SOCK');
                },
                fn () => $this->sshAgentConnection()
                    ->withoutHostKeyVerification()
                    ->group('platform-agent')
                    ->run('printf agent')
                    ->output(),
            ]);

            $this->assertSame('agent', $output);
            $this->assertSame($agentSocket, $during);
            $this->assertSame($agentSocket, getenv('SSH_AUTH_SOCK'));
        });

        $this->assertSame($originalSocket, getenv('SSH_AUTH_SOCK'));
    }

    /**
     * Require a configured second tenant identity before entering parallel branches.
     */
    protected function requireSecondTenantIdentity(): void
    {
        if ($this->sshSecondTenantUsername() === '') {
            $this->markTestSkipped('Set SSH_TEST_TENANT_B_USERNAME to run second-tenant SSH integration tests.');
        }

        if ($this->sshSecondTenantUsername() === $this->sshTestUsername()) {
            $this->markTestSkipped('Use a different SSH_TEST_TENANT_B_USERNAME to prove tenant credential isolation.');
        }

        $hasPrivateKey = $this->sshSecondTenantPrivateKeyPath() !== ''
            && is_file($this->sshSecondTenantPrivateKeyPath());

        if (! $hasPrivateKey && $this->sshSecondTenantPassword() === '') {
            $this->markTestSkipped('Set SSH_TEST_TENANT_B_PRIVATE_KEY_PATH or SSH_TEST_TENANT_B_PASSWORD to run second-tenant SSH integration tests.');
        }
    }
}

class TenantIsolationKnownHostRepository implements KnownHostRepository
{
    /** @var array<string, HostKeyFingerprint> */
    public array $fingerprintsByUsername = [];

    /**
     * Find a tenant's stored host-key fingerprint.
     */
    public function find(SshTarget $target): ?HostKeyFingerprint
    {
        return $this->fingerprintsByUsername[$this->username($target)] ?? null;
    }

    /**
     * Store a tenant's host-key fingerprint without replacing a conflict.
     */
    public function store(SshTarget $target, HostKeyFingerprint $fingerprint): void
    {
        $username = $this->username($target);
        $stored = $this->fingerprintsByUsername[$username] ?? null;

        if ($stored !== null && ! $stored->equals($fingerprint)) {
            throw new RuntimeException("The stored host key for [{$username}] conflicts with the accepted key.");
        }

        $this->fingerprintsByUsername[$username] = $fingerprint;
    }

    /**
     * Forget a tenant's stored host-key fingerprint.
     */
    public function forget(SshTarget $target): void
    {
        unset($this->fingerprintsByUsername[$this->username($target)]);
    }

    /**
     * Get the tenant username used by this test repository.
     */
    protected function username(SshTarget $target): string
    {
        return $target->sshUsername()
            ?? throw new RuntimeException('Tenant isolation tests require an SSH username.');
    }
}
