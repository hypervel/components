<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Database\Seeders\LandlordSeeder;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;
use RuntimeException;

class LandlordSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Assert the package migration creates the fixed landlord row.
     */
    public function testMigrationCreatesLandlordTenant(): void
    {
        $landlord = Tenant::query()->whereKey(Tenant::LANDLORD_KEY)->firstOrFail();

        $this->assertSame(Tenant::LANDLORD_SLUG, $landlord->slug);
        $this->assertSame(TenantStatus::Active, $landlord->status);
        $this->assertSame([], $landlord->settings);
    }

    /**
     * Assert recovery returns an existing coherent identity without repair.
     */
    public function testRecoveryReturnsExistingLandlordWithoutRepairingOtherFields(): void
    {
        DB::table('tenants')
            ->where('id', Tenant::LANDLORD_KEY)
            ->update([
                'name' => 'Custom Landlord',
                'status' => TenantStatus::Suspended->value,
            ]);

        $landlord = $this->landlordSeeder()->ensureLandlordExists();

        $this->assertSame('Custom Landlord', $landlord->name);
        $this->assertSame(TenantStatus::Suspended, $landlord->status);
    }

    /**
     * Assert recovery recreates a missing landlord row.
     */
    public function testRecoveryCreatesMissingLandlordTenant(): void
    {
        DB::table('tenants')->where('id', Tenant::LANDLORD_KEY)->delete();

        $repository = $this->app->make(TenantRepository::class);
        $this->assertNull($repository->findByKey(Tenant::LANDLORD_KEY));
        $this->assertNull($repository->findBySlug(Tenant::LANDLORD_SLUG));

        $landlord = $this->landlordSeeder()->ensureLandlordExists();

        $this->assertSame(Tenant::LANDLORD_KEY, $landlord->id);
        $this->assertSame(Tenant::LANDLORD_SLUG, $landlord->slug);
        $this->assertSame(TenantStatus::Active, $landlord->status);
        $this->assertSame([], $landlord->settings);
        $this->assertNotNull($landlord->activated_at);
        $this->assertSame($landlord->id, $repository->findByKey(Tenant::LANDLORD_KEY)?->getTenantKey());
        $this->assertSame($landlord->id, $repository->findBySlug(Tenant::LANDLORD_SLUG)?->getTenantKey());
    }

    /**
     * Assert recovery rejects a nil-key row with the wrong slug.
     */
    public function testRecoveryRejectsWrongLandlordSlug(): void
    {
        DB::table('tenants')
            ->where('id', Tenant::LANDLORD_KEY)
            ->update(['slug' => 'wrong-landlord']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'must use the reserved slug [landlord]',
        );

        $this->landlordSeeder()->ensureLandlordExists();
    }

    /**
     * Assert recovery rejects another tenant holding the landlord slug.
     */
    public function testRecoveryRejectsForeignLandlordSlugHolder(): void
    {
        DB::table('tenants')->where('id', Tenant::LANDLORD_KEY)->delete();
        DB::table('tenants')->insert([
            'id' => '018f89b4-8c37-7af8-a207-cc7ca9781383',
            'name' => 'Conflict',
            'slug' => Tenant::LANDLORD_SLUG,
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Tenant [018f89b4-8c37-7af8-a207-cc7ca9781383] owns the reserved landlord slug',
        );

        $this->landlordSeeder()->ensureLandlordExists();
    }

    /**
     * Create a fresh landlord seeder.
     */
    protected function landlordSeeder(): LandlordSeeder
    {
        return $this->app->build(LandlordSeeder::class);
    }
}
