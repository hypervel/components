<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Ssh\Exceptions\RateLimitException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\SshManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

#[WithConfig('ssh.governance.per_target_concurrency', 1)]
#[WithConfig('ssh.governance.per_group_concurrency', 1)]
#[WithConfig('ssh.governance.per_group_rate', 0)]
#[WithConfig('ssh.governance.per_group_rate_window', 60)]
#[WithConfig('ssh.governance.wait_timeout', 0)]
#[WithConfig('ssh.governance.rate_wait_timeout', 0)]
#[WithConfig('ssh.governance.sleep', 10)]
#[WithConfig('ssh.governance.lease_ttl', 3)]
#[WithConfig('ssh.governance.lease_refresh_interval', 1)]
class GovernanceTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    /**
     * Assert concurrency leases are held across checkout and released on return.
     */
    public function testConcurrencyLeaseIsHeldAcrossCheckoutAndReleasedOnDisconnect(): void
    {
        $group = $this->group('held-checkout');
        $session = $this->sshConnection()->withoutHostKeyVerification()->group($group)->connect();
        $blocked = false;

        try {
            try {
                $this->sshConnection()->withoutHostKeyVerification()->group($group)->connect();
                $this->fail('Expected checkout to be blocked while the first session is held.');
            } catch (ConcurrencyLimitException) {
                $blocked = true;
            }
        } finally {
            $session->disconnect();
        }

        $this->assertTrue($blocked);

        $result = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group($group)
            ->run('printf released');

        $this->assertSame('released', $result->output());
    }

    #[WithConfig('ssh.governance.per_group_concurrency', 0)]
    public function testMatchingExplicitLimitIsInheritedOnlyWhileTheNestedScopeIsOpen(): void
    {
        $target = $this->sshConnection()->withoutHostKeyVerification()->group($this->group('nested-checkout'));
        $target->session(function (Session $outer) use ($target): void {
            config(['ssh.governance.per_target_concurrency' => 2]);
            $inner = (clone $target)->timeout(2);

            (clone $target)->limits(perTarget: 1)->session(function (Session $middle) use ($outer, $inner): void {
                $this->assertSame($outer, $middle);
                try {
                    $inner->session(fn () => $this->fail('The outer session already holds the slot.'));
                    $this->fail('Expected a concurrency limit error.');
                } catch (ConcurrencyLimitException) {
                    $this->assertTrue($middle->run('true')->successful());
                }
            });

            $inner->session(fn (Session $new) => $this->assertNotSame($outer, $new));
            $target->session(fn (Session $restored) => $this->assertSame($outer, $restored));
        });
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testShortCommandKeepsItsSlotDuringSetupAndConnectedListeners(bool $duringSetup): void
    {
        $group = $this->group('delayed-listener');
        $target = $this->sshConnection()->withoutHostKeyVerification()->group($group)->timeout(1)->limits(perTarget: 1, perGroup: 0);
        $blocked = false;
        $wait = function () use ($target, &$blocked): bool {
            usleep(3_100_000);
            try {
                $this->governor()->acquire($target)->release();
            } catch (ConcurrencyLimitException) {
                $blocked = true;
            }

            return true;
        };
        if ($duringSetup) {
            $target->verifyHostKeyUsing($wait);
        } else {
            $this->app->make('events')->listen(SessionConnected::class, $wait);
        }

        $this->assertTrue($target->run('true')->successful());
        $this->assertTrue($blocked);
    }

    /**
     * Assert a later lease timeout rolls back earlier acquired leases.
     */
    public function testLaterLeaseTimeoutRollsBackEarlierLease(): void
    {
        $group = $this->group('rollback');
        $heldGroupLease = $this->governor()->acquire(
            $this->governorConnection('held-group')->group($group)->limits(perTarget: 0, perGroup: 1)
        );

        try {
            $blockedConnection = $this->governorConnection('rolled-back-target')
                ->group($group)
                ->limits(perTarget: 1, perGroup: 1);

            try {
                $this->governor()->acquire($blockedConnection);
                $this->fail('Expected group concurrency timeout.');
            } catch (ConcurrencyLimitException) {
                $targetOnlyLease = $this->governor()->acquire(
                    $this->governorConnection('rolled-back-target')->limits(perTarget: 1, perGroup: 0)
                );

                $this->assertTrue($targetOnlyLease->hasLeases());
                $targetOnlyLease->release();
            }
        } finally {
            $heldGroupLease->release();
        }
    }

    /**
     * Assert refreshing a held lease extends its Redis TTL.
     */
    public function testRefreshExtendsHeldLeaseTtl(): void
    {
        $connection = $this->governorConnection('refresh')->limits(perTarget: 1, perGroup: 0);
        $lease = $this->governor()->acquire($connection);

        try {
            usleep(1_100_000);

            $decayedLifetime = $lease->getRemainingLifetime();

            $this->assertTrue($lease->refresh());

            $refreshedLifetime = $lease->getRemainingLifetime();

            $this->assertNotNull($decayedLifetime);
            $this->assertNotNull($refreshedLifetime);
            $this->assertGreaterThan($decayedLifetime, $refreshedLifetime);
        } finally {
            $lease->release();
        }
    }

    /**
     * Assert a leaked lease is reclaimed after its TTL.
     */
    #[WithConfig('ssh.governance.lease_ttl', 1)]
    public function testLeakedLeaseIsReclaimedAfterLeaseTtl(): void
    {
        $connection = $this->governorConnection('reclaim')->limits(perTarget: 1, perGroup: 0);
        $leakedLease = $this->governor()->acquire($connection);
        $blocked = false;

        try {
            try {
                $this->governor()->acquire($connection);
                $this->fail('Expected leaked lease to block the next checkout before its TTL expires.');
            } catch (ConcurrencyLimitException) {
                $blocked = true;
            }

            $this->assertTrue($blocked);

            usleep(1_200_000);

            $reclaimedLease = $this->governor()->acquire($connection);
            try {
                $this->expectException(ConcurrencyLimitException::class);
                $leakedLease->ensureRemaining(0);
            } finally {
                $leakedLease->release();
                $this->assertTrue($reclaimedLease->refresh());
                $reclaimedLease->release();
            }
        } finally {
            $leakedLease->release();
        }
    }

    /**
     * Assert opening a held session consumes no rate token but operations do.
     */
    #[WithConfig('ssh.governance.per_group_rate', 1)]
    public function testHeldSessionOpeningConsumesNoRateTokenButEachOperationDoes(): void
    {
        $session = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group($this->group('session-rate'))
            ->connect();

        try {
            $this->assertSame('first', $session->run('printf first')->output());

            $this->expectException(RateLimitException::class);

            $session->run('printf second');
        } finally {
            $session->disconnect();
        }
    }

    /**
     * Assert rate timeouts throw the rate-specific exception.
     */
    #[WithConfig('ssh.governance.per_target_concurrency', 0)]
    #[WithConfig('ssh.governance.per_group_concurrency', 0)]
    #[WithConfig('ssh.governance.per_group_rate', 1)]
    public function testRateWaitTimeoutFailsFastWithRateLimitException(): void
    {
        $connection = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group($this->group('rate-exception'));

        $this->assertSame('first', $connection->run('printf first')->output());

        $this->expectException(RateLimitException::class);

        $connection->run('printf second');
    }

    /**
     * Assert no group skips per-group concurrency and rate governance.
     */
    #[WithConfig('ssh.governance.per_target_concurrency', 0)]
    #[WithConfig('ssh.governance.per_group_rate', 1)]
    public function testNoGroupSkipsPerGroupGovernance(): void
    {
        $first = $this->sshConnection()->withoutHostKeyVerification()->run('printf first');
        $second = $this->sshConnection()->withoutHostKeyVerification()->run('printf second');

        $this->assertSame('first', $first->output());
        $this->assertSame('second', $second->output());
    }

    /**
     * Assert group-scoped leases are distinct under governance.
     */
    #[WithConfig('ssh.governance.per_target_concurrency', 0)]
    public function testTenantGroupsUseDistinctGovernanceLeases(): void
    {
        $firstGroup = $this->group('tenant-a');
        $secondGroup = $this->group('tenant-b');

        $firstSession = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group($firstGroup)
            ->connect();

        $secondSession = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group($secondGroup)
            ->connect();

        try {
            $this->assertInstanceOf(Session::class, $firstSession);
            $this->assertInstanceOf(Session::class, $secondSession);

            $this->expectException(ConcurrencyLimitException::class);

            $this->sshConnection()->withoutHostKeyVerification()->group($firstGroup)->connect();
        } finally {
            $secondSession->disconnect();
            $firstSession->disconnect();
        }
    }

    /**
     * Assert routes sharing one bastion also share its target lease.
     */
    public function testSharedBastionConsumesOneSharedTargetLease(): void
    {
        $this->requireSshTopology(requireFinalHost: true);
        $bastion = $this->sshTopologyBastion();
        $firstSession = $this->sshTopologyNode(
            $this->sshTopologyTargetHost(),
            $this->sshTopologyTargetPort(),
        )
            ->through($bastion)
            ->limits(perTarget: 1, perGroup: 0)
            ->connect();
        $blocked = false;

        try {
            try {
                $this->sshTopologyNode(
                    $this->sshTopologyFinalHost(),
                    $this->sshTopologyFinalPort(),
                )
                    ->through($bastion)
                    ->limits(perTarget: 1, perGroup: 0)
                    ->connect();
                $this->fail('Expected the shared bastion lease to block the second route.');
            } catch (ConcurrencyLimitException) {
                $blocked = true;
            }
        } finally {
            $firstSession->disconnect();
        }

        $this->assertTrue($blocked);
    }

    /**
     * Get the SSH connection governor.
     */
    protected function governor(): ConnectionGovernor
    {
        return $this->app->make(ConnectionGovernor::class);
    }

    /**
     * Create a pending connection for direct governor assertions.
     */
    protected function governorConnection(string $host): PendingConnection
    {
        return $this->app->make(SshManager::class)->to($host);
    }

    /**
     * Get an isolated group key for this test process.
     */
    protected function group(string $suffix): string
    {
        return 'ssh-governance:' . getmypid() . ':' . $suffix;
    }
}
