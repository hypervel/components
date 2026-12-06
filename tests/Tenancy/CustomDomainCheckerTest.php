<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\CustomDomainChecker;
use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\DomainEnabled;
use Hypervel\Tenancy\Events\DomainValidated;
use Hypervel\Tenancy\Events\DomainVerificationExpired;
use Hypervel\Tenancy\Events\DomainVerified;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\TestWith;

use function bin2hex;
use function random_bytes;
use function str_repeat;

class CustomDomainCheckerTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Assert a confirming ownership check advances proof once.
     */
    public function testVerificationAdvancesProofAndEmitsOnlyOneTransition(): void
    {
        [$tenant, $domain] = $this->domain();
        $resolver = new RecordingDnsResolver;
        $events = 0;
        $this->app->make(Dispatcher::class)->listen(
            DomainVerified::class,
            function () use (&$events): void {
                ++$events;
            },
        );

        CarbonImmutable::setTestNow('2026-07-26 12:00:00');
        $first = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->verify($domain),
        );

        CarbonImmutable::setTestNow('2026-07-26 13:00:00');
        $second = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->verify($first),
        );

        $this->assertTrue($second->is_verified);
        $this->assertSame(
            '2026-07-26 13:00:00',
            $second->verified_at?->format('Y-m-d H:i:s'),
        );
        $this->assertSame(DnsVerificationOutcome::Verified, $second->verification_outcome);
        $this->assertSame(1, $events);
    }

    public function testRoutingValidationDoesNotPostponeOwnershipReverification(): void
    {
        [$tenant, $domain] = $this->domain();
        $validated = $this->checkFor($tenant, fn () => $this->checker(new RecordingDnsResolver)->validate($domain));

        $this->assertTrue($validated->is_validated);
        $this->assertNull($validated->verification_checked_at);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testScheduledChecksContinueWhenADomainOrItsTenantIsDeletedDuringDns(bool $deleteOwner): void
    {
        [, $deleted] = $this->domain();
        [, $surviving] = $this->domain('surviving.example.com');
        $resolver = new RecordingDnsResolver;
        $resolver->beforeVerify = static function (string $hostname) use ($resolver, $deleted, $deleteOwner): void {
            if ($hostname !== $deleted->domain) {
                return;
            }

            $resolver->beforeVerify = null;
            TenantDomain::query()->whereKey($deleted->getKey())->delete();
            if ($deleteOwner) {
                $deleted->getConnection()->table('tenants')->where('id', $deleted->tenant_id)->delete();
            }
        };

        $this->assertSame(1, $this->checker($resolver)->checkDue());
        $this->assertDatabaseHas('tenant_domains', ['id' => $surviving->id, 'is_verified' => true]);
    }

    /**
     * Assert a single-axis success does not reset shared health history.
     */
    public function testSingleAxisSuccessDoesNotResetFailureCount(): void
    {
        [$tenant, $domain] = $this->domain();
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill(['verification_failures' => 2])->save();
        });

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker(
                new RecordingDnsResolver,
            )->verify($domain),
        );

        $this->assertTrue($result->is_verified);
        $this->assertSame(2, $result->verification_failures);
    }

    /**
     * Assert authoritative failures use the configured hysteresis window.
     */
    public function testAuthoritativeFailuresDisableOnlyAtTheThreshold(): void
    {
        $this->app->make(Repository::class)->set(
            'tenancy.domains.disable_after_failures',
            2,
        );
        [$tenant, $domain] = $this->servingDomain();
        $resolver = new RecordingDnsResolver(
            verification: DnsVerificationOutcome::RecordMissing,
        );
        $expired = 0;
        $this->app->make(Dispatcher::class)->listen(
            DomainVerificationExpired::class,
            function () use (&$expired): void {
                ++$expired;
            },
        );

        $first = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertTrue($first->is_verified);
        $this->assertTrue($first->is_validated);
        $this->assertNotNull($first->activated_at);
        $this->assertNull($first->disabled_at);
        $this->assertSame(1, $first->verification_failures);
        $this->assertSame(
            DnsVerificationOutcome::RecordMissing,
            $first->verification_outcome,
        );

        $second = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($first),
        );

        $this->assertTrue($second->is_verified);
        $this->assertTrue($second->is_validated);
        $this->assertNotNull($second->disabled_at);
        $this->assertNull($second->activated_at);
        $this->assertSame(2, $second->verification_failures);
        $this->assertSame(1, $expired);
    }

    /**
     * Assert one combined health pass increments the counter only once.
     */
    public function testCombinedAuthoritativeFailuresCountOnce(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $resolver = new RecordingDnsResolver(
            DnsVerificationOutcome::NxDomain,
            DnsValidationOutcome::RecordMissing,
        );

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertSame(1, $result->verification_failures);
    }

    /**
     * Assert timeout-only health passes preserve the failure counter.
     */
    public function testTimeoutOnlyPassPreservesFailureCount(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill(['verification_failures' => 2])->save();
        });
        $resolver = new RecordingDnsResolver(
            DnsVerificationOutcome::Timeout,
            DnsValidationOutcome::Timeout,
        );

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertSame(2, $result->verification_failures);
        $this->assertSame(DnsVerificationOutcome::Timeout, $result->verification_outcome);
        $this->assertSame(DnsValidationOutcome::Timeout, $result->validation_outcome);
    }

    /**
     * Assert complete health success resets the shared counter.
     */
    public function testCompleteHealthSuccessResetsFailureCount(): void
    {
        [$tenant, $domain] = $this->domain();
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill(['verification_failures' => 2])->save();
        });
        $verified = 0;
        $validated = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            DomainVerified::class,
            function () use (&$verified): void {
                ++$verified;
            },
        );
        $events->listen(
            DomainValidated::class,
            function () use (&$validated): void {
                ++$validated;
            },
        );

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker(
                new RecordingDnsResolver,
            )->check($domain),
        );

        $this->assertTrue($result->is_verified);
        $this->assertTrue($result->is_validated);
        $this->assertSame(0, $result->verification_failures);
        $this->assertSame(1, $verified);
        $this->assertSame(1, $validated);
    }

    /**
     * Assert enabling requires complete fresh proof and never auto-activates.
     */
    public function testEnableRequiresCompleteSuccessAndLeavesActivationExplicit(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill([
                'disabled_at' => CarbonImmutable::now(),
                'activated_at' => null,
                'verification_failures' => 7,
            ])->save();
        });
        $enabled = 0;
        $this->app->make(Dispatcher::class)->listen(
            DomainEnabled::class,
            function () use (&$enabled): void {
                ++$enabled;
            },
        );

        $failed = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker(
                new RecordingDnsResolver(
                    DnsVerificationOutcome::Verified,
                    DnsValidationOutcome::Timeout,
                ),
            )->enable($domain),
        );

        $this->assertNotNull($failed->disabled_at);
        $this->assertSame(7, $failed->verification_failures);
        $this->assertSame(0, $enabled);

        $enabledDomain = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker(
                new RecordingDnsResolver,
            )->enable($failed),
        );

        $this->assertNull($enabledDomain->disabled_at);
        $this->assertNull($enabledDomain->activated_at);
        $this->assertSame(0, $enabledDomain->verification_failures);
        $this->assertSame(1, $enabled);
    }

    /**
     * Assert disabled rows are not checked or counted.
     */
    public function testCheckSkipsDisabledRows(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill([
                'disabled_at' => CarbonImmutable::now(),
                'activated_at' => null,
                'verification_failures' => 3,
            ])->save();
        });
        $resolver = new RecordingDnsResolver(
            DnsVerificationOutcome::RecordMissing,
            DnsValidationOutcome::RecordMissing,
        );

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertSame(0, $resolver->verificationCalls);
        $this->assertSame(0, $resolver->validationCalls);
        $this->assertSame(3, $result->verification_failures);
    }

    /**
     * Assert the fleet check visits only due custom domains with eligible owners.
     */
    #[DefineEnvironment('withPlatformDomain')]
    public function testCheckDueUsesTheCustomDomainDuePredicate(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');
        $dueTenant = $this->tenant();
        $recentTenant = $this->tenant();
        $disabledTenant = $this->tenant();
        $archivedTenant = $this->tenant();
        $platformTenant = $this->tenant();

        $due = $this->checkFor(
            $dueTenant,
            static fn (): TenantDomain => TenantDomain::create([
                'domain' => 'due.example.com',
                'type' => 'app',
            ]),
        );
        $recent = $this->checkFor(
            $recentTenant,
            static fn (): TenantDomain => TenantDomain::create([
                'domain' => 'recent.example.com',
                'type' => 'app',
            ]),
        );
        $disabled = $this->checkFor(
            $disabledTenant,
            static fn (): TenantDomain => TenantDomain::create([
                'domain' => 'disabled.example.com',
                'type' => 'app',
            ]),
        );
        $this->checkFor(
            $archivedTenant,
            static fn (): TenantDomain => TenantDomain::create([
                'domain' => 'archived.example.com',
                'type' => 'app',
            ]),
        );
        $this->checkFor(
            $platformTenant,
            static fn (): TenantDomain => TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'platform-due',
                'base_domain' => 'example.com',
                'type' => 'app',
            ]),
        );

        $this->checkFor($recentTenant, function () use ($recent): void {
            $recent->forceFill([
                'verification_checked_at' => CarbonImmutable::now(),
            ])->save();
        });
        $this->checkFor($disabledTenant, function () use ($disabled): void {
            $disabled->forceFill([
                'disabled_at' => CarbonImmutable::now(),
            ])->save();
        });
        $archivedTenant->withLifecycleMutation(
            function () use ($archivedTenant): void {
                $archivedTenant->status = TenantStatus::Archived;
                $archivedTenant->archived_at = CarbonImmutable::now();
                $archivedTenant->purge_eligible_at = CarbonImmutable::now();
                $archivedTenant->save();
            },
        );
        $resolver = new RecordingDnsResolver;

        $checked = $this->checker($resolver)->checkDue();

        $this->assertSame(1, $checked);
        $this->assertSame(1, $resolver->verificationCalls);
        $this->assertSame(1, $resolver->validationCalls);
        $this->assertTrue(
            $this->checkFor(
                $dueTenant,
                static fn (): ?bool => $due->fresh()?->is_verified,
            ),
        );
    }

    /**
     * Assert scheduled checking cannot change an imported domain into drift.
     */
    public function testCheckDueSkipsImportShellBeforeFailureThreshold(): void
    {
        $tenant = Tenant::create([
            'name' => 'Import',
            'slug' => 'import',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
        ]);
        $domain = $this->checkFor(
            $tenant,
            static fn (): TenantDomain => TenantDomain::create([
                'domain' => 'import.example.com',
                'type' => 'app',
            ]),
        );
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill(['verification_failures' => 6])->save();
        });
        $this->freezeAsImportShell($tenant);
        $resolver = new RecordingDnsResolver(
            DnsVerificationOutcome::RecordMissing,
            DnsValidationOutcome::RecordMissing,
        );

        $checked = $this->checker($resolver)->checkDue();
        $fresh = $this->checkFor(
            $tenant,
            static fn (): TenantDomain => $domain->newQuery()
                ->findOrFail($domain->id),
        );

        $this->assertSame(0, $checked);
        $this->assertSame(0, $resolver->verificationCalls);
        $this->assertSame(0, $resolver->validationCalls);
        $this->assertSame(6, $fresh->verification_failures);
        $this->assertNull($fresh->disabled_at);
    }

    /**
     * Assert a same-second concurrent apply cannot double-count a failure.
     */
    public function testStateComparisonRejectsSameSecondConcurrentApply(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');
        [$tenant, $domain] = $this->servingDomain();
        $resolver = new RecordingDnsResolver(
            verification: DnsVerificationOutcome::RecordMissing,
        );
        $resolver->beforeVerify = function () use ($domain): void {
            /** @var TenantDomain $concurrent */
            $concurrent = $domain->newQuery()->findOrFail($domain->id);
            $concurrent->forceFill([
                'verification_checked_at' => CarbonImmutable::now(),
                'verification_outcome' => DnsVerificationOutcome::RecordMissing,
                'verification_failures' => 1,
            ])->save();
        };

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertSame(1, $result->verification_failures);
        $this->assertNull($result->disabled_at);
    }

    /**
     * Assert owner archival during DNS I/O discards the stale result.
     */
    public function testArchivedOwnerDiscardsInFlightOutcome(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $resolver = new RecordingDnsResolver(
            verification: DnsVerificationOutcome::RecordMissing,
        );
        $resolver->beforeVerify = function () use ($tenant): void {
            $tenant->withLifecycleMutation(function () use ($tenant): void {
                $tenant->status = TenantStatus::Archived;
                $tenant->archived_at = CarbonImmutable::now();
                $tenant->purge_eligible_at = CarbonImmutable::now();
                $tenant->save();
            });
        };

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertSame(0, $result->verification_failures);
        $this->assertNull($result->verification_outcome);
    }

    /**
     * Assert import provenance landing during DNS discards the stale outcome.
     */
    public function testImportShellCreatedDuringDnsDiscardsInFlightOutcome(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $this->checkFor($tenant, function () use ($domain): void {
            $domain->forceFill(['verification_failures' => 6])->save();
        });
        $resolver = new RecordingDnsResolver(
            DnsVerificationOutcome::RecordMissing,
            DnsValidationOutcome::RecordMissing,
        );
        $resolver->beforeVerify = function () use ($tenant): void {
            $tenant->withLifecycleMutation(function () use ($tenant): void {
                $tenant->status = TenantStatus::Provisioning;
                $tenant->imported_manifest_hash = str_repeat('a', 32);
                $tenant->save();
            });
        };

        $result = $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker($resolver)
                ->check($domain),
        );

        $this->assertSame(6, $result->verification_failures);
        $this->assertNull($result->disabled_at);
        $this->assertNotNull($result->activated_at);
        $this->assertNull($result->verification_outcome);
        $this->assertNull($result->validation_outcome);
    }

    #[DefineEnvironment('useSessionPool')]
    public function testDnsLookupsRunWithoutHoldingIdleSessions(): void
    {
        [$tenant, $domain] = $this->servingDomain();
        $sessions = $this->app->make(PoolManager::class)->pool('sessions');
        $borrowed = [];
        $resolver = new RecordingDnsResolver;
        $resolver->beforeVerify = static function () use ($sessions, &$borrowed): void {
            $borrowed[] = $sessions->getBorrowedCount();
            // A resolver may query too; the routing lookup must not wait with its session.
            DB::connection('sessions')->selectOne('select 1');
        };
        $resolver->beforeValidate = static function () use ($sessions, &$borrowed): void {
            $borrowed[] = $sessions->getBorrowedCount();
        };

        $this->checkFor($tenant, function () use ($resolver, $domain): TenantDomain {
            DB::connection('sessions')->selectOne('select 1');

            return $this->checker($resolver)->check($domain);
        });

        $this->assertSame([0, 0], $borrowed);
    }

    /**
     * Assert platform rows never enter custom DNS checking.
     */
    #[DefineEnvironment('withPlatformDomain')]
    public function testRejectsPlatformDomains(): void
    {
        $tenant = $this->tenant();
        $domain = $this->checkFor($tenant, function (): TenantDomain {
            return TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'acme',
                'base_domain' => 'example.com',
                'type' => 'app',
            ]);
        });

        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage('applies only to custom domains');

        $this->checkFor(
            $tenant,
            fn (): TenantDomain => $this->checker(
                new RecordingDnsResolver,
            )->verify($domain),
        );
    }

    /**
     * Create the custom-domain checker.
     */
    protected function checker(DnsResolver $resolver): CustomDomainChecker
    {
        return new CustomDomainChecker(
            $resolver,
            $this->app->make(Repository::class),
            $this->app->make(Dispatcher::class),
            $this->app->make(TenancyManager::class),
        );
    }

    /**
     * Create a customer tenant and unproved custom domain.
     *
     * @return array{Tenant, TenantDomain}
     */
    protected function domain(string $hostname = 'customer.example.com'): array
    {
        $tenant = $this->tenant();
        $domain = $this->checkFor($tenant, static function () use ($hostname): TenantDomain {
            return TenantDomain::create([
                'domain' => $hostname,
                'type' => 'app',
            ]);
        });

        return [$tenant, $domain];
    }

    /**
     * Create a serving custom domain.
     *
     * @return array{Tenant, TenantDomain}
     */
    protected function servingDomain(): array
    {
        [$tenant, $domain] = $this->domain();

        $this->checkFor($tenant, function () use ($domain): void {
            $now = CarbonImmutable::now();
            $domain->forceFill([
                'is_verified' => true,
                'verified_at' => $now,
                'is_validated' => true,
                'validated_at' => $now,
                'activated_at' => $now,
            ])->save();
        });

        return [$tenant, $domain];
    }

    /**
     * Create a customer tenant.
     */
    protected function tenant(): Tenant
    {
        return Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme-' . bin2hex(random_bytes(4)),
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Configure the platform domain used by platform-specific tests.
     */
    protected function withPlatformDomain(Application $app): void
    {
        $app->make(Repository::class)->set(
            'tenancy.domains.platform_domains.app',
            [
                'base_domain' => 'example.com',
                'role' => 'app',
                'primary' => true,
            ],
        );
    }

    /**
     * Configure a pool with a single physical session.
     */
    protected function useSessionPool(Application $app): void
    {
        $app->make(Repository::class)->set('database.connections.sessions', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1, 'wait_timeout' => 1.0],
        ]);
    }

    /**
     * Mark a provisioning tenant as an incomplete import shell.
     */
    protected function freezeAsImportShell(Tenant $tenant): void
    {
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->imported_manifest_hash = str_repeat('a', 32);
            $tenant->save();
        });
    }

    /**
     * Run a callback in tenant context.
     */
    protected function checkFor(Tenant $tenant, Closure $callback): mixed
    {
        return $this->app
            ->make(TenancyManager::class)
            ->forTenant($tenant, $callback);
    }
}

class RecordingDnsResolver implements DnsResolver
{
    public int $verificationCalls = 0;

    public int $validationCalls = 0;

    public ?Closure $beforeVerify = null;

    public ?Closure $beforeValidate = null;

    /**
     * Create the recording DNS resolver.
     */
    public function __construct(
        public DnsVerificationOutcome $verification = DnsVerificationOutcome::Verified,
        public DnsValidationOutcome $validation = DnsValidationOutcome::Valid,
    ) {
    }

    /**
     * Return the configured ownership outcome.
     */
    public function verify(
        string $hostname,
        string $token,
    ): DnsVerificationOutcome {
        ++$this->verificationCalls;
        ($this->beforeVerify ?? static fn (): null => null)($hostname);

        return $this->verification;
    }

    /**
     * Return the configured routing outcome.
     */
    public function validate(
        string $hostname,
        string $role,
    ): DnsValidationOutcome {
        ++$this->validationCalls;
        ($this->beforeValidate ?? static fn (): null => null)();

        return $this->validation;
    }
}
