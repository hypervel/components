<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Rules\ExistsForTenant;
use Hypervel\Tenancy\Rules\UniqueForTenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Validation\Rule;

#[WithConfig('database.default', 'testing')]
class TenantValidationRulesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Prepare the validation fixture table.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_validation_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
            $table->string('kind');
            $table->timestamp('deleted_at')->nullable();
        });
    }

    /**
     * Assert the provider registers Laravel-style rule factories.
     */
    public function testProviderRegistersTenantRuleFactories(): void
    {
        $this->assertInstanceOf(
            UniqueForTenant::class,
            Rule::uniqueForTenant('tenant_validation_records'),
        );
        $this->assertInstanceOf(
            ExistsForTenant::class,
            Rule::existsForTenant('tenant_validation_records'),
        );
    }

    /**
     * Assert ambient presence checks use only the current tenant.
     */
    public function testAmbientRulesAreScopedToTheCurrentTenant(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $this->record($tenant, 'shared');
        $this->record($otherTenant, 'other-only');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $validator = Validator::make(
            [
                'duplicate' => 'shared',
                'available' => 'other-only',
                'present' => 'shared',
                'foreign' => 'other-only',
            ],
            [
                'duplicate' => [
                    Rule::uniqueForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
                'available' => [
                    Rule::uniqueForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
                'present' => [
                    Rule::existsForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
                'foreign' => [
                    Rule::existsForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
            ],
        );

        $this->assertTrue($validator->errors()->has('duplicate'));
        $this->assertFalse($validator->errors()->has('available'));
        $this->assertFalse($validator->errors()->has('present'));
        $this->assertTrue($validator->errors()->has('foreign'));
    }

    /**
     * Assert an explicit tenant wins over landlord context.
     */
    public function testExplicitTenantWinsOverAmbientContext(): void
    {
        $tenant = $this->tenant('acme');
        $this->record($tenant, 'shared');
        $this->app->make(TenancyManager::class)->actAsLandlord();

        $validator = Validator::make(
            [
                'duplicate' => 'shared',
                'present' => 'shared',
            ],
            [
                'duplicate' => [
                    Rule::uniqueForTenant(
                        'tenant_validation_records',
                        'name',
                        tenant: $tenant,
                    ),
                ],
                'present' => [
                    Rule::existsForTenant(
                        'tenant_validation_records',
                        'name',
                        tenant: $tenant->id,
                    ),
                ],
            ],
        );

        $this->assertTrue($validator->errors()->has('duplicate'));
        $this->assertFalse($validator->errors()->has('present'));
    }

    /**
     * Assert rules fail validation without querying when no tenant exists.
     */
    public function testRulesFailWithoutTenantContext(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $validator = Validator::make(
            [
                'unique' => 'value',
                'exists' => 'value',
            ],
            [
                'unique' => [
                    Rule::uniqueForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
                'exists' => [
                    Rule::existsForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
            ],
        );

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('unique'));
        $this->assertTrue($validator->errors()->has('exists'));
        $this->assertSame([], DB::getQueryLog());
    }

    /**
     * Assert ambient tenancy is read when validation executes.
     */
    public function testRuleUsesTheTenantCurrentAtValidationTime(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $this->record($otherTenant, 'other-only');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $rule = Rule::uniqueForTenant(
            'tenant_validation_records',
            'name',
        );
        $tenancy->setTenant($otherTenant);

        $validator = Validator::make(
            ['name' => 'other-only'],
            ['name' => [$rule]],
        );

        $this->assertTrue($validator->fails());
    }

    /**
     * Assert unique rules retain the standard fluent constraints.
     */
    public function testUniqueRuleRetainsStandardFluentConstraints(): void
    {
        $tenant = $this->tenant('acme');
        $recordId = $this->record($tenant, 'shared', 'active');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $ignoringCurrent = Validator::make(
            ['name' => 'shared'],
            [
                'name' => [
                    Rule::uniqueForTenant(
                        'tenant_validation_records',
                        'name',
                    )->ignore($recordId),
                ],
            ],
        );
        $differentKind = Validator::make(
            ['name' => 'shared'],
            [
                'name' => [
                    Rule::uniqueForTenant(
                        'tenant_validation_records',
                        'name',
                    )->where('kind', 'archived'),
                ],
            ],
        );

        $this->assertTrue($ignoringCurrent->passes());
        $this->assertTrue($differentKind->passes());
    }

    /**
     * Assert wildcard checks use Hypervel's batched presence verifier.
     */
    public function testWildcardRulesUseBatchedPresenceQueries(): void
    {
        $tenant = $this->tenant('acme');
        $this->record($tenant, 'alpha');
        $this->record($tenant, 'beta');
        $this->record($tenant, 'gamma');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $validator = Validator::make(
            [
                'items' => [
                    ['name' => 'alpha'],
                    ['name' => 'beta'],
                    ['name' => 'gamma'],
                ],
            ],
            [
                'items.*.name' => [
                    Rule::existsForTenant(
                        'tenant_validation_records',
                        'name',
                    ),
                ],
            ],
        );

        $this->assertTrue($validator->passes());
        $this->assertCount(1, DB::getQueryLog());
    }

    /**
     * Create a customer tenant fixture.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Create a validation record fixture.
     */
    protected function record(
        Tenant $tenant,
        string $name,
        string $kind = 'active',
    ): string {
        $id = (string) Str::uuid7();

        DB::table('tenant_validation_records')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => $name,
            'kind' => $kind,
            'deleted_at' => null,
        ]);

        return $id;
    }
}
