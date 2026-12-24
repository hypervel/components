<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\CustomDomainChecker;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\TenantAccessGrantRepository;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Testing\FakeDnsResolver;
use Hypervel\Testbench\Attributes\WithConfig;
use PDO;
use Workbench\App\Models\User;

#[WithConfig('database.default', 'testing')]
class TenantRepositoryReadRoutingTest extends TestCase
{
    use DatabaseTruncation;

    public function testTenantAndDomainLookupsSeeCommittedChangesWhileTheReplicaLags(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $domain = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            static fn (): TenantDomain => TenantDomain::factory()
                ->verified()->validated()->activated()->primary()->create(['domain' => 'shop.example.com']),
        );
        $repository = $this->app->make(TenantRepository::class);

        $this->assertSame(TenantStatus::Active, $repository->findByKey($tenant->id)?->getTenantStatus());
        $this->assertNotNull($repository->findByHostname($domain->domain));
        $this->assertSame($domain->domain, $repository->primaryHostname($tenant->id, $domain->type));

        $replica = new PDO('sqlite::memory:');
        $replica->prepare('create table tenants as select ? as id, ? as slug, ? as status')
            ->execute([$tenant->id, $tenant->slug, $tenant->status->value]);
        $replica->prepare("create table tenant_domains as select ? as tenant_id, ? as domain, ? as type, ? as registrable_domain,
            1 as is_primary, 1 as is_verified, 1 as is_validated, 'serve' as canonical_behavior,
            current_timestamp as activated_at, null as disabled_at")
            ->execute([$tenant->id, $domain->domain, $domain->type, $domain->registrable_domain]);

        $tenant->slug = 'renamed';
        $tenant->save();
        $domains = $this->app->make(TenantDomainManager::class);
        $domains->disable($domain);
        $domains->add($tenant, 'shop.example.net', 'app');
        $this->app->make(SuspendTenant::class)->handle($tenant);

        $this->withReplica($replica, function () use ($tenant, $repository, $domain): void {
            $this->assertSame('active', DB::table('tenants')->where('id', $tenant->id)->value('status'));
            $this->assertSame(TenantStatus::Suspended, $repository->findByKey($tenant->id)?->getTenantStatus());
            $this->assertSame($tenant->id, $repository->findBySlug('renamed')?->getTenantKey());
            $this->assertNull($repository->findByHostname($domain->domain));
            $this->assertNull($repository->primaryHostname($tenant->id, $domain->type));

            $this->assertFalse(DB::table('tenant_domains')->where('registrable_domain', 'example.net')->exists());
            $this->assertThrows(
                static fn () => $repository->ensureLandlordDomainIsAvailable('example.net'),
                MisconfigurationException::class,
            );
        });
    }

    public function testDomainCommandsUseCurrentStateWhileTheReplicaLags(): void
    {
        config([
            'tenancy.domains.platform_domains.app' => ['base_domain' => 'old.example.com', 'role' => 'app', 'primary' => true],
            'tenancy.domains.disable_after_failures' => 2,
        ]);
        $this->app->instance(DnsResolver::class, new FakeDnsResolver(DnsVerificationOutcome::RecordMissing));
        $domains = $this->app->make(TenantDomainManager::class);
        $tenant = Tenant::factory()->create();
        $custom = $domains->add($tenant, 'shop.example.net', 'app');
        $domains->addPlatform($tenant, 'app', 'shop');
        config(['tenancy.domains.platform_domains.app.base_domain' => 'new.example.com']);

        $replica = new PDO('sqlite::memory:');
        $replica->prepare("create table tenants as select ? as id, 'active' as status, null as imported_manifest_hash")
            ->execute([$tenant->id]);
        $replica->exec('create table tenant_domains (id, tenant_id, platform_domain_key, base_domain, disabled_at, verification_checked_at)');

        $this->withReplica($replica, function () use ($domains, $custom): void {
            $this->assertSame($custom->id, $domains->find($custom->id)?->id);
            $this->assertSame(1, $domains->rebasePlatform('app')->changed);
            $this->assertSame(1, $domains->verify($custom)->verification_failures);
        });

        // The replica has received the domain but not its first failed check.
        $replica->prepare('insert into tenant_domains (id, tenant_id) values (?, ?)')
            ->execute([$custom->id, $tenant->id]);
        $this->withReplica($replica, function () use ($domains, $custom): void {
            $checked = $this->app->make(CustomDomainChecker::class)->checkDue();
            $this->assertNull($domains->find($custom->id)->disabled_at);
            $this->assertSame(0, $checked);
        });
    }

    public function testDeactivatedGrantStaysInactiveWhileTheReplicaLags(): void
    {
        $tenant = Tenant::factory()->create();
        $subject = (new User)->forceFill(['id' => 1]);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $repository = $this->app->make(TenantAccessGrantRepository::class);
        $grant = $manager->grant($subject, $tenant, 'owner');
        $this->assertNotNull($repository->find($subject, $tenant));

        $replica = new PDO('sqlite::memory:');
        $replica->prepare('create table tenant_access_grants as select ? as tenant_id, ? as subject_type,
            cast(? as integer) as subject_id, ? as grant_type, 1 as is_active')
            ->execute([$tenant->id, $grant->subject_type, $grant->subject_id, $grant->grant_type]);
        $manager->deactivate($subject, $tenant);

        $this->withReplica($replica, function () use ($repository, $subject, $tenant): void {
            $this->assertSame(1, DB::table('tenant_access_grants')->value('is_active'));
            $this->assertNull($repository->find($subject, $tenant));
        });
    }

    /**
     * Route ordinary reads to the replica for the duration of the assertions.
     */
    private function withReplica(PDO $replica, Closure $callback): void
    {
        $connection = DB::connection();
        $original = $connection->getRawReadPdo();
        $connection->setReadPdo($replica);

        try {
            $callback();
        } finally {
            $connection->setReadPdo($original);
        }
    }
}
