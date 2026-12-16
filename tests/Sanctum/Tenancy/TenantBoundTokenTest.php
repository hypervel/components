<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum\Tenancy;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function hash;

#[WithConfig('database.default', 'testing')]
class TenantBoundTokenTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Prepare the token fixture table.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_bound_token_fixtures', function (
            Blueprint $table,
        ): void {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('token')->nullable();
            $table->string('name')->default('Original');
            $table->timestamps();
        });
    }

    /**
     * Assert creation fills a missing tenant key from context.
     */
    public function testFillsTheCurrentTenantKeyOnCreation(): void
    {
        $tenant = $this->tenant(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
        );
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $token = new TenantBoundTokenFixture;
        $token->save();

        $this->assertSame($tenant->id, $token->tenant_id);
        $this->assertTrue($token->belongsToTenant($tenant));
        $this->assertTrue($token->belongsToTenant($tenant->id));
    }

    /**
     * Assert creation accepts the current tenant key when preset.
     */
    public function testAcceptsTheCurrentTenantKeyWhenPreset(): void
    {
        $tenant = $this->tenant(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
        );
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $token = (new TenantBoundTokenFixture)->forceFill([
            'tenant_id' => $tenant->id,
        ]);

        $this->assertTrue($token->save());
        $this->assertSame($tenant->id, $token->tenant_id);
    }

    /**
     * Assert creation rejects a preset tenant from another context.
     */
    public function testRejectsAConflictingPresetTenantKey(): void
    {
        $this->app->make(TenancyManager::class)->setTenant(
            $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d9'),
        );
        $token = (new TenantBoundTokenFixture)->forceFill([
            'tenant_id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542da',
        ]);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('Remove the preset tenant key');

        $token->save();
    }

    /**
     * Assert token creation requires established tenant context.
     */
    public function testRejectsCreationWithoutTenantContext(): void
    {
        $this->expectException(TenantContextMissingException::class);

        (new TenantBoundTokenFixture)->save();
    }

    public function testListingsAndDeletesStayWithinTheCurrentTenant(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $firstTenant = $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d9');
        $secondTenant = $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542da');
        $first = $tenancy->forTenant($firstTenant, fn () => TenantBoundTokenFixture::create());
        $second = $tenancy->forTenant($secondTenant, fn () => TenantBoundTokenFixture::create());

        $this->assertSame(2, TenantBoundTokenFixture::count());
        $tenancy->setTenant($firstTenant);
        $this->assertSame([$first->id], TenantBoundTokenFixture::query()->from('tenant_bound_token_fixtures', 'tokens')->pluck('tokens.id')->all());
        $this->assertSame(1, TenantBoundTokenFixture::query()->delete());

        $tenancy->forgetTenant();
        $this->assertSame([$second->id], TenantBoundTokenFixture::pluck('id')->all());
    }

    #[DataProvider('crossTenantWrites')]
    public function testAuthenticationLookupDoesNotPermitCrossTenantWrites(string $operation, bool $changeOwner): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $owner = $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d9');
        $current = $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542da');
        $token = $tenancy->forTenant($owner, fn () => TenantBoundTokenFixture::forceCreate([
            'token' => hash('sha256', 'plain-token'),
        ]));
        $tenancy->setTenant($current);

        $found = TenantBoundTokenFixture::findToken($token->id . '|plain-token');
        $this->assertNotNull($found);

        if ($changeOwner) {
            $found->tenant_id = $current->id;
        }

        try {
            $operation === 'delete' ? $found->delete() : $found->forceFill(['name' => 'Changed'])->save();
            $this->fail('A cross-tenant credential write must fail.');
        } catch (TenantMismatchException) {
            $this->assertDatabaseHas('tenant_bound_token_fixtures', [
                'id' => $token->id,
                'tenant_id' => $owner->id,
                'name' => 'Original',
            ]);
        }
    }

    /**
     * Provide eventful writes with unchanged and altered ownership.
     */
    public static function crossTenantWrites(): array
    {
        return [
            'delete' => ['delete', false],
            'update' => ['update', false],
            'changed owner before delete' => ['delete', true],
            'changed owner before update' => ['update', true],
        ];
    }

    public function testCentralPartialModelWritesAndDeliberateBypassRemainAvailable(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $owner = $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d9');
        $token = $tenancy->forTenant($owner, fn () => TenantBoundTokenFixture::create());
        $partial = TenantBoundTokenFixture::query()->select(['id', 'name'])->findOrFail($token->id);

        $this->assertTrue($partial->forceFill(['name' => 'Central'])->save());
        $this->assertDatabaseHas('tenant_bound_token_fixtures', ['id' => $token->id, 'name' => 'Central']);

        $tenancy->setTenant($this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542da'));
        $tenancy->withoutTenantScope(fn () => $partial->delete());
        $this->assertDatabaseMissing('tenant_bound_token_fixtures', ['id' => $token->id]);
    }

    public function testFrozenTenantsCannotMutateCredentials(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $tenant = $this->tenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d9');
        $tenancy->setTenant($tenant);
        $token = TenantBoundTokenFixture::create();
        $tenant->status = TenantStatus::Archived;

        $deleting = false;
        TenantBoundTokenFixture::deleting(static function () use (&$deleting): void {
            $deleting = true;
        });

        try {
            $token->delete();
            $this->fail('An archived tenant must not delete credentials.');
        } catch (TenantArchivedException) {
            $this->assertDatabaseHas($token->getTable(), ['id' => $token->getKey()]);
            $this->assertFalse($deleting, 'The ownership observer must reject the change before subsequent deletion listeners run.');
        }
    }

    /**
     * Create an in-memory tenant fixture.
     */
    protected function tenant(string $key): Tenant
    {
        return (new Tenant)->forceFill([
            'id' => $key,
            'status' => TenantStatus::Active,
        ]);
    }
}

/**
 * @property string $tenant_id
 */
class TenantBoundTokenFixture extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;

    protected ?string $table = 'tenant_bound_token_fixtures';
}
