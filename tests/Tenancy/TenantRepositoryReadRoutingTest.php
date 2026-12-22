<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\WithConfig;
use PDO;

#[WithConfig('database.default', 'testing')]
class TenantRepositoryReadRoutingTest extends TestCase
{
    use DatabaseTruncation;

    public function testCacheRefillsSeeSuspensionAndDomainDisablementWhileTheReplicaLags(): void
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
        $replica->prepare("create table tenant_domains as select ? as tenant_id, ? as domain, ? as type,
            1 as is_primary, 1 as is_verified, 1 as is_validated, 'serve' as canonical_behavior,
            current_timestamp as activated_at, null as disabled_at")
            ->execute([$tenant->id, $domain->domain, $domain->type]);

        $tenant->slug = 'renamed';
        $tenant->save();
        $this->app->make(TenantDomainManager::class)->disable($domain);
        $this->app->make(SuspendTenant::class)->handle($tenant);

        $connection = DB::connection();
        $original = $connection->getRawReadPdo();
        $connection->setReadPdo($replica);

        try {
            $this->assertSame('active', $connection->table('tenants')->where('id', $tenant->id)->value('status'));
            $this->assertSame(TenantStatus::Suspended, $repository->findByKey($tenant->id)?->getTenantStatus());
            $this->assertSame($tenant->id, $repository->findBySlug('renamed')?->getTenantKey());
            $this->assertNull($repository->findByHostname($domain->domain));
            $this->assertNull($repository->primaryHostname($tenant->id, $domain->type));
        } finally {
            $connection->setReadPdo($original);
        }
    }
}
