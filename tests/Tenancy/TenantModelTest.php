<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantModelTest;

use Closure;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ActivateTenant;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Builders\TenantEloquentBuilder;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Throwable;

use function in_array;
use function range;
use function sprintf;
use function str_repeat;
use function str_replace;
use function strtoupper;
use function substr_count;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class TenantModelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Prepare the tenant-owned fixture table.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedInteger('quota')->default(0);
        });

        Schema::create('tenant_owned_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
            $table->unsignedInteger('quota')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Assert tenant roots normalize slugs and preserve object-shaped settings.
     */
    public function testTenantRootNormalizesIdentityAndSettings(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => ' AcMe ',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        $this->assertSame('acme', $tenant->slug);
        $this->assertSame([], $tenant->settings);
        $this->assertInstanceOf(CarbonImmutable::class, $tenant->created_at);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-z]+$/',
            $tenant->shortKey(),
        );

        $stored = DB::table('tenants')
            ->where('id', $tenant->id)
            ->value('settings');

        $this->assertSame('{}', $stored);
    }

    /**
     * Assert compact tenant keys round-trip without storing another identity.
     */
    public function testTenantShortKeysAreCanonicalAndLossless(): void
    {
        $landlord = new Tenant(['id' => Tenant::LANDLORD_KEY]);
        $maximum = new Tenant([
            'id' => 'ffffffff-ffff-ffff-ffff-ffffffffffff',
        ]);

        $this->assertSame('0', $landlord->shortKey());
        $this->assertSame(
            Tenant::LANDLORD_KEY,
            Tenant::keyFromShortKey('0'),
        );
        $this->assertSame(
            'f5lxx1zz5pnorynqglhzmsp33',
            $maximum->shortKey(),
        );
        $this->assertSame(
            'ffffffff-ffff-ffff-ffff-ffffffffffff',
            Tenant::keyFromShortKey('f5lxx1zz5pnorynqglhzmsp33'),
        );

        foreach (range(1, 10) as $_) {
            $key = (string) Str::uuid7();
            $tenant = new Tenant(['id' => $key]);

            $this->assertSame(
                $key,
                Tenant::keyFromShortKey($tenant->shortKey()),
            );
        }
    }

    /**
     * Assert non-canonical compact keys fail without throwing.
     */
    public function testTenantShortKeyDecoderRejectsInvalidInput(): void
    {
        foreach ([
            '',
            '00',
            '01',
            'A',
            '-1',
            'f5lxx1zz5pnorynqglhzmsp34',
            '10000000000000000000000000',
        ] as $shortKey) {
            $this->assertNull(
                Tenant::keyFromShortKey($shortKey),
                "Expected [{$shortKey}] to be rejected.",
            );
        }
    }

    /**
     * Assert canonical tenant keys include only nil or lowercase UUIDv7.
     */
    public function testTenantKeyCanonicalization(): void
    {
        $uuid = (string) Str::uuid7();

        $this->assertTrue(Tenant::isCanonicalKey(Tenant::LANDLORD_KEY));
        $this->assertTrue(Tenant::isCanonicalKey($uuid));
        $this->assertFalse(Tenant::isCanonicalKey(strtoupper($uuid)));
        $this->assertFalse(Tenant::isCanonicalKey(str_replace('-', '', $uuid)));
        $this->assertFalse(Tenant::isCanonicalKey((string) Str::uuid()));
    }

    /**
     * Assert the shared write-freeze predicate matches the lifecycle matrix.
     */
    public function testTenantWriteFreezePredicateMatchesLifecycleMatrix(): void
    {
        foreach (TenantStatus::cases() as $status) {
            $this->assertSame(
                $status === TenantStatus::Archived,
                Tenant::isWriteFrozenState($status, null),
            );
            $this->assertSame(
                in_array($status, [
                    TenantStatus::Provisioning,
                    TenantStatus::Archived,
                ], true),
                Tenant::isWriteFrozenState($status, str_repeat('a', 32)),
            );
        }
    }

    /**
     * Assert lifecycle eligibility predicates own their complete boundaries.
     */
    public function testTenantLifecycleEligibilityPredicates(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = new Tenant([
            'status' => TenantStatus::Archived,
            'purge_eligible_at' => CarbonImmutable::now()->addSecond(),
        ]);

        $this->assertTrue($tenant->isRecoveryWindowOpen());
        $this->assertFalse($tenant->isOrdinaryPurgeEligible());

        $tenant->purge_eligible_at = CarbonImmutable::now();

        $this->assertFalse($tenant->isRecoveryWindowOpen());
        $this->assertTrue($tenant->isOrdinaryPurgeEligible());

        $tenant->purge_eligible_at = null;

        $this->assertFalse($tenant->isRecoveryWindowOpen());
        $this->assertFalse($tenant->isOrdinaryPurgeEligible());

        foreach ([
            TenantStatus::Active,
            TenantStatus::Suspended,
            TenantStatus::Maintenance,
        ] as $status) {
            $tenant->status = $status;
            $tenant->purge_eligible_at = CarbonImmutable::now()->subSecond();

            $this->assertFalse($tenant->isRecoveryWindowOpen());
            $this->assertFalse($tenant->isOrdinaryPurgeEligible());
        }

        $tenant->status = TenantStatus::Provisioning;

        foreach ([null, str_repeat('a', 32)] as $manifestHash) {
            $tenant->imported_manifest_hash = $manifestHash;

            $this->assertFalse($tenant->isRecoveryWindowOpen());
            $this->assertTrue($tenant->isOrdinaryPurgeEligible());
        }

        $landlord = new Tenant([
            'id' => Tenant::LANDLORD_KEY,
            'status' => TenantStatus::Archived,
            'purge_eligible_at' => CarbonImmutable::now()->addSecond(),
        ]);

        $this->assertFalse($landlord->isRecoveryWindowOpen());
        $this->assertFalse($landlord->isOrdinaryPurgeEligible());

        $landlord->status = TenantStatus::Provisioning;

        $this->assertFalse($landlord->isRecoveryWindowOpen());
        $this->assertFalse($landlord->isOrdinaryPurgeEligible());
    }

    /**
     * Assert ordinary tenant creation requires a canonical UUIDv7 key.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testTenantRootRejectsNonCanonicalKey(): void
    {
        $key = (string) Str::uuid();

        try {
            Tenant::create([
                'id' => $key,
                'name' => 'Acme',
                'status' => TenantStatus::Active,
            ]);

            $this->fail('The non-canonical tenant key should have thrown.');
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                "key [{$key}]",
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'canonical lowercase UUIDv7',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert ordinary tenant creation cannot claim the landlord key.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testTenantRootRejectsReservedLandlordKey(): void
    {
        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('nil UUID is reserved');

        Tenant::create([
            'id' => Tenant::LANDLORD_KEY,
            'name' => 'Impostor',
            'status' => TenantStatus::Active,
        ]);
    }

    /**
     * Assert reserved slugs cannot be assigned to customer tenants.
     */
    public function testTenantRootRejectsReservedSlug(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tenant slug [admin] is reserved.');

        Tenant::create([
            'name' => 'Acme',
            'slug' => 'ADMIN',
            'status' => TenantStatus::Active,
        ]);
    }

    /**
     * Assert tenant slugs cannot normalize to an empty value.
     */
    public function testTenantRootRejectsEmptySlug(): void
    {
        $tenant = new Tenant;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tenant slugs cannot be empty.');

        $tenant->slug = '  ';
    }

    /**
     * Assert the fixed landlord may use its reserved slug.
     */
    public function testLandlordAcceptsItsReservedSlug(): void
    {
        $tenant = new Tenant;
        $tenant->setRawAttributes(['id' => Tenant::LANDLORD_KEY], true);

        $tenant->slug = Tenant::LANDLORD_SLUG;

        $this->assertSame(Tenant::LANDLORD_SLUG, $tenant->slug);
    }

    /**
     * Assert application tenants may customize slug normalization.
     */
    public function testTenantRootUsesOverriddenSlugNormalization(): void
    {
        $tenant = new CustomSlugNormalizationTenant;

        $tenant->slug = ' AcMe ';

        $this->assertSame('custom-acme', $tenant->slug);
    }

    /**
     * Assert slug normalization and reservation are reusable model rules.
     */
    public function testTenantExposesSlugRules(): void
    {
        $tenant = new Tenant;

        $this->assertSame('acme', $tenant->normalizeSlug(' AcMe '));
        $this->assertTrue($tenant->isReservedSlug('admin'));
        $this->assertTrue($tenant->isReservedSlug(Tenant::LANDLORD_SLUG));
        $this->assertFalse($tenant->isReservedSlug('acme'));
    }

    /**
     * Assert lifecycle columns are owned by lifecycle actions.
     */
    public function testTenantRootRejectsDirectLifecycleWrites(): void
    {
        $new = new Tenant(['name' => 'Shell', 'status' => TenantStatus::Provisioning]);
        $new->import_finalization = ['skipped_rows' => []];
        $this->assertThrows(fn () => $new->save(), TenantLifecycleException::class, 'Tenant column [import_finalization]');

        $tenant = $this->tenant('acme');
        $tenant->import_finalization = ['skipped_rows' => []];
        $this->assertThrows(fn () => $tenant->save(), TenantLifecycleException::class, 'Tenant column [import_finalization]');
        $tenant->refresh();
        $tenant->status = TenantStatus::Suspended;

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('Tenant column [status]');

        $tenant->save();
    }

    /**
     * Assert an incomplete import shell freezes ordinary root writes.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testImportShellRejectsOrdinaryRootWritesBeforeSql(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
        ]);
        $this->freezeAsImportShell($tenant);
        $tenant->name = 'Changed';

        $this->assertWriteOperationsRejected(
            ['root instance update' => fn (): bool => $tenant->save()],
            TenantLifecycleException::class,
            'incomplete import shell',
        );
    }

    public function testSetupCanWriteScopedRowsButCannotChangeOrActivateTheRoot(): void
    {
        $tenant = Tenant::create(['name' => 'Setup', 'status' => TenantStatus::Provisioning]);
        $hash = str_repeat('a', 32);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['skipped_rows' => []],
        ])->save());
        $tenancy = $this->app->make(TenancyManager::class);
        $write = static fn () => TenantOwnedRecord::create(['name' => 'Restored']);
        $this->assertThrows(fn () => $tenancy->forTenant($tenant, $write), TenantLifecycleException::class);
        $tenancy->withImportFinalization($tenant, $hash, function () use ($tenant, $write): void {
            $this->assertSame($tenant->id, $write()->tenant_id);
            $this->assertThrows(fn () => $tenant->update(['name' => 'Changed']), TenantLifecycleException::class);
            $this->assertThrows(fn () => $this->app->make(ActivateTenant::class)->handle($tenant), TenantLifecycleException::class);
        });
    }

    /**
     * Assert root bulk writes remain refused when events are disabled.
     */
    public function testTenantRootRejectsOrdinaryBulkWrites(): void
    {
        $tenant = $this->tenant('acme');

        $tenant->name = 'Instance Save';
        $tenant->save();

        $this->assertSame('Instance Save', $tenant->fresh()->name);

        try {
            Tenant::query()
                ->whereKey($tenant->id)
                ->update(['name' => 'Changed']);

            $this->fail('The root bulk update should have thrown.');
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                'bulk operation [update]',
                $exception->getMessage(),
            );
        }

        try {
            Tenant::withoutEvents(function () use ($tenant): void {
                Tenant::query()
                    ->whereKey($tenant->id)
                    ->update(['name' => 'Changed']);
            });

            $this->fail('Event suppression should not authorize a bulk root update.');
        } catch (TenantLifecycleException) {
            $this->assertSame(
                'Instance Save',
                DB::table('tenants')->where('id', $tenant->id)->value('name'),
            );
        }
    }

    /**
     * Assert quiet instance deletion reaches only its marked builder.
     */
    public function testTenantRootAllowsOnlyQuietInstanceDeletion(): void
    {
        $tenant = $this->tenant('acme');

        try {
            $tenant->delete();

            $this->fail('Ordinary tenant deletion should have thrown.');
        } catch (TenantLifecycleException) {
            $this->assertDatabaseHas('tenants', ['id' => $tenant->id]);
        }

        $this->assertTrue($tenant->deleteQuietly());
        $this->assertDatabaseMissing('tenants', ['id' => $tenant->id]);
    }

    /**
     * Assert root array-form touches remain protected bulk operations.
     */
    public function testTenantRootRejectsArrayTouch(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [touch]');

        Tenant::query()
            ->whereKey($tenant->id)
            ->touch(['created_at', 'updated_at']);
    }

    /**
     * Assert the instance-persistence allowance is exact to one builder.
     */
    public function testTenantRootRejectsListenerCreatedBulkBuilder(): void
    {
        $tenant = $this->tenant('acme');

        Tenant::saving(function (Tenant $saving): void {
            $saving->newQuery()
                ->whereKey($saving->id)
                ->update(['name' => 'Listener Bulk Write']);
        });

        $tenant->name = 'Ordinary Save';

        try {
            $tenant->save();

            $this->fail('The listener-created bulk update should have thrown.');
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString(
                'bulk operation [update]',
                $exception->getMessage(),
            );
        }

        $this->expectException(TenantLifecycleException::class);

        Tenant::query()
            ->whereKey($tenant->id)
            ->update(['name' => 'Later Bulk Write']);
    }

    /**
     * Assert instance counter methods remain protected bulk operations.
     */
    public function testTenantRootRejectsInstanceCounterMutation(): void
    {
        $tenant = $this->tenant('acme')->refresh();

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [increment]');

        $tenant->increment('quota');
    }

    /**
     * Assert root multi-column increments remain protected bulk operations.
     */
    public function testTenantRootRejectsIncrementEach(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [incrementEach]');

        Tenant::query()
            ->whereKey($tenant->id)
            ->incrementEach(['quota' => 1]);
    }

    public function testTenantRootRejectsUpdateFrom(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [updateFrom]');

        Tenant::query()
            ->whereKey($tenant->id)
            ->updateFrom(['name' => 'Changed']);
    }

    /**
     * Assert root multi-column decrements remain protected bulk operations.
     */
    public function testTenantRootRejectsDecrementEach(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [decrementEach]');

        Tenant::query()
            ->whereKey($tenant->id)
            ->decrementEach(['quota' => 1]);
    }

    /**
     * Assert counter extras cannot mutate action-owned lifecycle columns.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testTenantRootCounterExtrasCannotMutateLifecycleColumns(): void
    {
        $tenant = $this->tenant('acme');

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [incrementEach]');

        Tenant::query()
            ->whereKey($tenant->id)
            ->incrementEach(
                ['quota' => 1],
                ['status' => TenantStatus::Archived->value],
            );
    }

    /**
     * Assert static root inserts cannot bypass creation invariants.
     */
    public function testTenantRootRejectsBulkInsert(): void
    {
        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('bulk operation [insert]');

        Tenant::query()->insert([
            'id' => '018f89b4-8c37-7af8-a207-cc7ca9781383',
            'name' => 'Bulk',
            'slug' => 'bulk',
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
        ]);
    }

    /**
     * Assert returning inserts cannot bypass tenant-root creation invariants.
     */
    public function testTenantRootRejectsInsertOrIgnoreReturning(): void
    {
        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage(
            'bulk operation [insertOrIgnoreReturning]',
        );

        Tenant::query()->insertOrIgnoreReturning([
            'id' => '018f89b4-8c37-7af8-a207-cc7ca9781383',
            'name' => 'Bulk',
            'slug' => 'bulk',
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
        ]);
    }

    /**
     * Assert tenant-scoped models may declare a guarded builder subclass.
     */
    public function testTenantScopedModelUsesDeclaredGuardedBuilder(): void
    {
        $this->assertInstanceOf(
            CustomTenantEloquentBuilder::class,
            CustomBuilderTenantOwnedRecord::query(),
        );
    }

    /**
     * Assert tenant-scoped models may declare a guarded static builder.
     */
    public function testTenantScopedModelUsesDeclaredGuardedStaticBuilder(): void
    {
        $this->assertInstanceOf(
            StaticTenantEloquentBuilder::class,
            StaticBuilderTenantOwnedRecord::query(),
        );
    }

    /**
     * Assert tenant-owned relations target the configured tenant model.
     */
    public function testTenantScopedRelationUsesConfiguredTenantModel(): void
    {
        config(['tenancy.tenant_model' => ConfiguredTenantModel::class]);

        $this->assertInstanceOf(
            ConfiguredTenantModel::class,
            (new TenantOwnedRecord)->tenant()->getRelated(),
        );
    }

    /**
     * Assert tenant-scoped models reject builders that drop write guards.
     */
    public function testTenantScopedModelRejectsIncompatibleBuilder(): void
    {
        try {
            InvalidBuilderTenantOwnedRecord::query();

            $this->fail(
                'The incompatible tenant-scoped builder should have thrown.',
            );
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                Builder::class,
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                InvalidBuilderTenantOwnedRecord::class,
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                TenantEloquentBuilder::class,
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert tenant-scoped models reject static builders that drop write guards.
     */
    public function testTenantScopedModelRejectsIncompatibleStaticBuilder(): void
    {
        try {
            InvalidStaticBuilderTenantOwnedRecord::query();

            $this->fail(
                'The incompatible tenant-scoped static builder should have thrown.',
            );
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                InvalidStaticEloquentBuilder::class,
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                InvalidStaticBuilderTenantOwnedRecord::class,
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                TenantEloquentBuilder::class,
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert scoped reads fail without ambient tenant context.
     */
    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testScopedReadsFailWithoutTenantContext(): void
    {
        $this->expectException(TenantContextMissingException::class);

        TenantOwnedRecord::query()->get();
    }

    /**
     * Assert scoped writes fail without ambient tenant context.
     */
    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testScopedWritesFailWithoutTenantContext(): void
    {
        $this->expectException(TenantContextMissingException::class);
        $this->expectExceptionMessage(
            'No tenant context is available for a write',
        );

        TenantOwnedRecord::create(['name' => 'Unowned']);
    }

    /**
     * Assert user predicates cannot widen the tenant scope.
     */
    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testScopeConjunctSurvivesUserPredicates(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $currentRecord = $this->ownedRecord($tenant, 'Current');
        $otherRecord = $this->ownedRecord($other, 'Other');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertSame(
            [$currentRecord->id],
            TenantOwnedRecord::query()->from('tenant_owned_records as records')->get()->modelKeys(),
        );
        $this->assertSame(
            [$currentRecord->id],
            TenantOwnedRecord::query()
                ->where('name', 'Current')
                ->orWhere('tenant_id', $other->id)
                ->pluck('id')
                ->all(),
        );
        $this->assertSame(
            [$currentRecord->id],
            TenantOwnedRecord::query()
                ->whereRaw('1 = 1 OR tenant_id = ?', [$other->id])
                ->pluck('id')
                ->all(),
        );
        $this->assertDatabaseHas('tenant_owned_records', [
            'id' => $otherRecord->id,
            'tenant_id' => $other->id,
        ]);
    }

    /**
     * Assert scoped writes inject and enforce the current tenant key.
     */
    public function testScopedWritesInjectAndEnforceOwnership(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($tenant, function () use ($tenant, $other): void {
            $record = TenantOwnedRecord::create(['name' => 'One']);

            $this->assertSame($tenant->id, $record->tenant_id);
            $this->assertSame($tenant->id, $record->tenant->id);

            try {
                TenantOwnedRecord::create([
                    'tenant_id' => $other->id,
                    'name' => 'Wrong',
                ]);

                $this->fail('The cross-tenant write should have thrown.');
            } catch (TenantMismatchException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    /**
     * Assert cross-tenant deletes report both ownership keys.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testCrossTenantDeleteReportsGivenAndCurrentKeys(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $record = $this->ownedRecord($tenant, 'Owned');
        $this->app->make(TenancyManager::class)->setTenant($other);

        try {
            $record->delete();

            $this->fail('The cross-tenant delete should have thrown.');
        } catch (TenantMismatchException $exception) {
            $this->assertStringContainsString(
                "belonging to tenant [{$tenant->id}]",
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                "tenant [{$other->id}] is current",
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert cross-tenant updates fail before changing the stored row.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testCrossTenantUpdateReportsGivenAndCurrentKeys(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $record = $this->ownedRecord($tenant, 'Owned');
        $this->app->make(TenancyManager::class)->setTenant($other);
        $record->name = 'Changed';

        try {
            $record->save();

            $this->fail('The cross-tenant update should have thrown.');
        } catch (TenantMismatchException $exception) {
            $this->assertStringContainsString(
                sprintf(
                    'Cannot move [%s] to tenant [%s]',
                    TenantOwnedRecord::class,
                    $tenant->id,
                ),
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                "tenant [{$other->id}] is current",
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseHas('tenant_owned_records', [
            'id' => $record->id,
            'tenant_id' => $tenant->id,
            'name' => 'Owned',
        ]);
    }

    /**
     * Assert bulk reads and writes affect only the current tenant.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testScopedBulkReadsAndWritesAffectOnlyCurrentTenant(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $currentRecord = $this->ownedRecord($tenant, 'Current');
        $otherRecord = $this->ownedRecord($other, 'Other');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertSame(
            [$currentRecord->id],
            TenantOwnedRecord::query()->get()->modelKeys(),
        );
        $this->assertSame(
            1,
            TenantOwnedRecord::query()->update(['name' => 'Updated']),
        );
        $this->assertDatabaseHas('tenant_owned_records', [
            'id' => $currentRecord->id,
            'name' => 'Updated',
        ]);
        $this->assertDatabaseHas('tenant_owned_records', [
            'id' => $otherRecord->id,
            'name' => 'Other',
        ]);

        $this->assertSame(1, TenantOwnedRecord::query()->delete());
        $this->assertDatabaseMissing('tenant_owned_records', [
            'id' => $currentRecord->id,
        ]);
        $this->assertDatabaseHas('tenant_owned_records', [
            'id' => $otherRecord->id,
            'tenant_id' => $other->id,
        ]);
    }

    /**
     * Assert returning inserts inject ownership into every inserted row.
     */
    public function testScopedInsertOrIgnoreReturningInjectsOwnership(): void
    {
        $tenant = $this->tenant('acme');
        $id = (string) Str::uuid7();

        $rows = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn () => TenantOwnedRecord::query()->insertOrIgnoreReturning(
                ['id' => $id, 'name' => 'Returning'],
                ['id', 'tenant_id'],
            ),
        );

        $this->assertCount(1, $rows);
        $this->assertSame($id, $rows->first()->id);
        $this->assertSame($tenant->id, $rows->first()->tenant_id);
    }

    /**
     * Assert Eloquent's fill-and-insert helpers retain ownership injection.
     */
    #[DataProvider('fillAndInsertMethodProvider')]
    public function testFillAndInsertHelpersInjectOwnership(
        string $method,
    ): void {
        $tenant = $this->tenant('acme');
        $id = (string) Str::uuid7();
        $attributes = ['id' => $id, 'name' => 'Filled'];

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use ($attributes, $method): void {
                $values = $method === 'fillAndInsertGetId'
                    ? $attributes
                    : [$attributes];

                TenantOwnedRecord::query()->{$method}($values);
            },
        );

        $this->assertSame(
            $tenant->id,
            DB::table('tenant_owned_records')
                ->where('id', $id)
                ->value('tenant_id'),
        );
    }

    /**
     * Provide Eloquent fill-and-insert helpers.
     *
     * @return array<string, array{string}>
     */
    public static function fillAndInsertMethodProvider(): array
    {
        return [
            'insert' => ['fillAndInsert'],
            'insert or ignore' => ['fillAndInsertOrIgnore'],
            'insert and return id' => ['fillAndInsertGetId'],
        ];
    }

    /**
     * Assert quiet creators remain deliberate privileged escape paths.
     *
     * @param class-string<Model> $model
     */
    #[DataProvider('quietCreatorProvider')]
    public function testQuietCreatorsRemainPrivilegedEscapes(
        string $model,
        string $method,
    ): void {
        if ($model === Tenant::class) {
            $created = Tenant::query()->{$method}([
                'name' => 'Quiet Root',
                'slug' => 'quiet-root',
                'status' => TenantStatus::Active,
                'settings' => [],
            ]);

            $this->assertTrue($created->exists);

            return;
        }

        $tenant = $this->tenant('acme');
        $created = $this->app->make(TenancyManager::class)
            ->withoutTenantScope(
                fn (): Model => TenantOwnedRecord::query()->{$method}([
                    'tenant_id' => $tenant->id,
                    'name' => 'Quiet Owned',
                ]),
            );

        $this->assertSame($tenant->id, $created->tenant_id);
    }

    /**
     * Provide quiet creator and builder combinations.
     *
     * @return array<string, array{class-string<Model>, string}>
     */
    public static function quietCreatorProvider(): array
    {
        return [
            'scoped create quietly' => [
                TenantOwnedRecord::class,
                'createQuietly',
            ],
            'scoped force-create quietly' => [
                TenantOwnedRecord::class,
                'forceCreateQuietly',
            ],
            'root create quietly' => [
                Tenant::class,
                'createQuietly',
            ],
            'root force-create quietly' => [
                Tenant::class,
                'forceCreateQuietly',
            ],
        ];
    }

    /**
     * Assert array-form touches remain scoped to the current tenant.
     */
    public function testScopedArrayTouchUpdatesOnlyCurrentTenant(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $record = $this->ownedRecord($tenant, 'Current');
        $otherRecord = $this->ownedRecord($other, 'Other');
        $oldTimestamp = '2020-01-01 00:00:00';

        DB::table('tenant_owned_records')->update([
            'created_at' => $oldTimestamp,
            'updated_at' => $oldTimestamp,
        ]);

        $affected = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): false|int => TenantOwnedRecord::query()
                ->touch(['created_at', 'updated_at']),
        );

        $this->assertSame(1, $affected);
        $this->assertNotSame(
            $oldTimestamp,
            DB::table('tenant_owned_records')
                ->where('id', $record->id)
                ->value('updated_at'),
        );
        $this->assertSame(
            $oldTimestamp,
            DB::table('tenant_owned_records')
                ->where('id', $otherRecord->id)
                ->value('updated_at'),
        );
    }

    public function testNumericUpdateColumnsCanStoreTheOwnershipColumnName(): void
    {
        Schema::table('tenant_owned_records', fn (Blueprint $table) => $table->string('2024')->nullable());
        $tenant = $this->tenant('acme');
        $record = $this->ownedRecord($tenant, 'Current');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        TenantOwnedRecord::query()->update(['2024' => 'tenant_id']);

        $this->assertSame('tenant_id', $record->fresh()->getAttribute('2024'));
    }

    public function testScopedUpsertAssignsAnExplicitZeroTimestampColumnOnce(): void
    {
        $this->app->make(TenancyManager::class)->setTenant($this->tenant('acme'));
        $model = new class extends TenantOwnedRecord {
            public const ?string UPDATED_AT = '0';

            protected ?string $table = 'tenant_owned_records';
        };

        $queries = DB::pretend(fn () => $model->newQuery()->upsert(
            [['name' => 'sample', '0' => '2026-01-01 00:00:00']],
            ['tenant_id', 'name'],
        ));

        $this->assertSame(1, substr_count($queries[0]['query'], '"0" = "excluded"."0"'));
    }

    #[TestWith(['update'])]
    #[TestWith(['increment'])]
    #[TestWith(['upsert'])]
    public function testQualifiedOwnerColumnIsRejectedBeforeSql(string $method): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $query = TenantOwnedRecord::query();
        $column = $query->getModel()->qualifyColumn('TENANT_ID');
        $this->expectException(TenantMismatchException::class);
        match ($method) {
            'update' => $query->update([$column => $tenant->id]),
            'increment' => $query->increment($column),
            'upsert' => $query->upsert([['name' => 'sample']], ['tenant_id', 'name'], [$column]),
        };
    }

    /**
     * Assert array-form touches reject the ownership column before SQL.
     */
    public function testScopedArrayTouchRejectsOwnershipColumnBeforeSql(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            TenantOwnedRecord::query()->touch([
                'updated_at',
                'tenant_id',
            ]);

            $this->fail('The ownership-column touch should have thrown.');
        } catch (TenantMismatchException $exception) {
            $this->assertStringContainsString(
                'ownership column [tenant_id]',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], DB::getQueryLog());
    }

    /**
     * Assert array-form touches inspect values just as Eloquent does.
     */
    public function testScopedArrayTouchRejectsAssociativeOwnershipColumn(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('ownership column [tenant_id]');

        TenantOwnedRecord::query()->touch([
            'ignored-key' => 'tenant_id',
        ]);
    }

    /**
     * Assert multi-column counters retain Eloquent timestamp maintenance.
     */
    public function testScopedIncrementEachMaintainsUpdatedAt(): void
    {
        $tenant = $this->tenant('acme');
        $record = $this->ownedRecord($tenant, 'Counter');
        $oldTimestamp = '2020-01-01 00:00:00';

        DB::table('tenant_owned_records')
            ->where('id', $record->id)
            ->update(['updated_at' => $oldTimestamp]);

        $affected = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): int => TenantOwnedRecord::query()
                ->whereKey($record->id)
                ->incrementEach(['quota' => 2]),
        );

        $this->assertSame(1, $affected);
        $this->assertSame(
            2,
            DB::table('tenant_owned_records')
                ->where('id', $record->id)
                ->value('quota'),
        );
        $this->assertNotSame(
            $oldTimestamp,
            DB::table('tenant_owned_records')
                ->where('id', $record->id)
                ->value('updated_at'),
        );
    }

    /**
     * Assert multi-column counters report the ownership column, not its amount.
     */
    public function testScopedIncrementEachNamesOwnershipColumn(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('ownership column [tenant_id]');

        TenantOwnedRecord::query()->incrementEach(['tenant_id' => 1]);
    }

    /**
     * Assert expression-valued ownership updates fail with the typed exception.
     */
    public function testScopedUpdateRejectsExpressionOwnershipValue(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('ownership column [tenant_id]');

        TenantOwnedRecord::query()->update([
            'tenant_id' => DB::raw(
                "'018f89b4-8c37-7af8-a207-cc7ca9781383'",
            ),
        ]);
    }

    /**
     * Assert expression-valued ownership inserts produce safe diagnostics.
     */
    public function testScopedInsertDescribesExpressionOwnershipValue(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage(
            'Hypervel\Database\Query\Expression',
        );

        TenantOwnedRecord::query()->insert([
            'id' => '018f89b4-8c37-7af8-a207-cc7ca9781383',
            'tenant_id' => DB::raw(
                "'018f89b4-8c37-7af8-a207-cc7ca9781384'",
            ),
            'name' => 'Expression',
        ]);
    }

    /**
     * Read partial projections without losing the tenant query constraint.
     */
    public function testScopedPartialReadsDoNotRequireTheOwnerColumn(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $foreign = $this->ownedRecord($other, 'Foreign');
        $record = $this->ownedRecord($tenant, 'Owned');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertSame('Owned', TenantOwnedRecord::query()->value('name'));
        $partial = TenantOwnedRecord::query()->firstOrFail(['id']);
        $this->assertSame($record->id, $partial->id);
        $this->assertFalse($partial->relationLoaded('tenant'));
        $this->assertNull(TenantOwnedRecord::query()->whereKey($foreign->id)->value('name'));
    }

    /**
     * Assert global-scope removal still requires hydration context.
     */
    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testUnscopedHydrationStillRequiresTenantContext(): void
    {
        $tenant = $this->tenant('acme');

        DB::table('tenant_owned_records')->insert([
            'id' => '018f89b4-8c37-7af8-a207-cc7ca9781383',
            'tenant_id' => $tenant->id,
            'name' => 'One',
        ]);

        $this->expectException(TenantContextMissingException::class);

        TenantOwnedRecord::withoutGlobalScopes()->first();
    }

    /**
     * Assert unscoped hydration still rejects another tenant's row.
     */
    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testUnscopedHydrationRejectsForeignOwner(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $record = $this->ownedRecord($tenant, 'Owned');
        $this->app->make(TenancyManager::class)->setTenant($other);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage(
            'row belonging to another tenant was hydrated',
        );

        TenantOwnedRecord::withoutGlobalScopes()->findOrFail($record->id);
    }

    /**
     * Assert the lexical bypass permits deliberate unscoped work.
     */
    public function testLexicalBypassPermitsExplicitOwnership(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);

        $record = $tenancy->withoutTenantScope(
            fn (): TenantOwnedRecord => TenantOwnedRecord::create([
                'tenant_id' => $tenant->id,
                'name' => 'One',
            ]),
        );

        $this->assertSame($tenant->id, $record->tenant_id);
        $this->assertFalse($tenancy->isBypassed());
    }

    /**
     * Assert archived tenant-owned data is frozen for ordinary writes.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testArchivedTenantRejectsOrdinaryWrites(): void
    {
        $tenant = $this->tenant('acme');
        $record = $this->ownedRecord($tenant, 'Existing');

        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now()->addDay();
            $tenant->save();
        });

        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $tenant->name = 'Changed';
        $record->name = 'Changed';

        $this->assertWriteOperationsRejected([
            'root instance update' => fn (): bool => $tenant->save(),
            'child create' => fn (): TenantOwnedRecord => TenantOwnedRecord::create(['name' => 'Frozen']),
            'child instance update' => fn (): bool => $record->save(),
            'child instance delete' => fn (): ?bool => $record->delete(),
            'child bulk update' => fn (): int => TenantOwnedRecord::query()
                ->whereKey($record->id)
                ->update(['name' => 'Bulk']),
            'child bulk delete' => fn (): mixed => TenantOwnedRecord::query()
                ->whereKey($record->id)
                ->delete(),
        ], TenantArchivedException::class, 'archived');
    }

    /**
     * Assert purger-owned cleanup remains scoped to one Archived tenant.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testExternalStateCleanupAllowsScopedArchivedWrites(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $record = $this->ownedRecord($tenant, 'Eventful');
        $bulk = $this->ownedRecord($tenant, 'Bulk');
        $this->ownedRecord($other, 'Other');

        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now();
            $tenant->save();
        });

        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $tenancy->withExternalStateCleanup(function () use ($record, $bulk, $tenant): void {
            $this->assertSame(
                [$tenant->getTenantKey()],
                TenantOwnedRecord::query()
                    ->distinct()
                    ->pluck('tenant_id')
                    ->all(),
            );

            $record->name = 'Changed';
            $record->save();
            TenantOwnedRecord::query()
                ->whereKey($bulk->id)
                ->update(['name' => 'Changed']);
        });

        $this->assertSame('Changed', $record->fresh()?->name);
        $this->assertSame('Changed', $bulk->fresh()?->name);

        $this->expectException(TenantArchivedException::class);
        TenantOwnedRecord::query()
            ->whereKey($record->id)
            ->update(['name' => 'Leaked']);
    }

    /**
     * Assert an incomplete import shell freezes ordinary child writes.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testImportShellRejectsOrdinaryChildWrites(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
        ]);
        $record = $this->ownedRecord($tenant, 'Existing');
        $this->freezeAsImportShell($tenant);
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $record->name = 'Changed';

        $this->assertWriteOperationsRejected([
            'child create' => fn (): TenantOwnedRecord => TenantOwnedRecord::create(['name' => 'Frozen']),
            'child instance update' => fn (): bool => $record->save(),
            'child instance delete' => fn (): ?bool => $record->delete(),
            'child bulk update' => fn (): int => TenantOwnedRecord::query()
                ->whereKey($record->id)
                ->update(['name' => 'Bulk']),
            'child bulk delete' => fn (): mixed => TenantOwnedRecord::query()
                ->whereKey($record->id)
                ->delete(),
        ], TenantLifecycleException::class, 'incomplete import shell');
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
     * Assert write operations fail before reaching the database.
     *
     * @param array<string, Closure(): mixed> $operations
     * @param class-string<Throwable> $exceptionClass
     */
    protected function assertWriteOperationsRejected(
        array $operations,
        string $exceptionClass,
        string $message,
    ): void {
        foreach ($operations as $name => $operation) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $thrown = null;

            try {
                $operation();
            } catch (Throwable $exception) {
                $thrown = $exception;
            }

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            if ($thrown === null) {
                $this->fail("The [{$name}] operation should have thrown.");
            }

            $this->assertInstanceOf($exceptionClass, $thrown, $name);
            $this->assertStringContainsString(
                $message,
                $thrown->getMessage(),
                $name,
            );
            $this->assertSame([], $queries, $name);
        }
    }

    /**
     * Create a tenant-owned record fixture.
     */
    protected function ownedRecord(
        Tenant $tenant,
        string $name,
    ): TenantOwnedRecord {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): TenantOwnedRecord => TenantOwnedRecord::create([
                'name' => $name,
            ]),
        );
    }
}

class TenantOwnedRecord extends Model
{
    use HasUuids;
    use TenantScoped;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'tenant_id',
        'name',
    ];
}

class CustomSlugNormalizationTenant extends Tenant
{
    /**
     * Normalize a tenant slug.
     */
    public function normalizeSlug(string $value): string
    {
        return 'custom-' . parent::normalizeSlug($value);
    }
}

class ConfiguredTenantModel extends Tenant
{
    protected ?string $table = 'tenants';
}

/**
 * @extends TenantEloquentBuilder<CustomBuilderTenantOwnedRecord>
 */
class CustomTenantEloquentBuilder extends TenantEloquentBuilder
{
}

#[UseEloquentBuilder(CustomTenantEloquentBuilder::class)]
class CustomBuilderTenantOwnedRecord extends TenantOwnedRecord
{
    protected ?string $table = 'tenant_owned_records';
}

#[UseEloquentBuilder(Builder::class)]
class InvalidBuilderTenantOwnedRecord extends TenantOwnedRecord
{
    protected ?string $table = 'tenant_owned_records';
}

/**
 * @extends TenantEloquentBuilder<StaticBuilderTenantOwnedRecord>
 */
class StaticTenantEloquentBuilder extends TenantEloquentBuilder
{
}

class StaticBuilderTenantOwnedRecord extends TenantOwnedRecord
{
    protected static string $builder = StaticTenantEloquentBuilder::class;

    protected ?string $table = 'tenant_owned_records';
}

class InvalidStaticEloquentBuilder extends Builder
{
}

class InvalidStaticBuilderTenantOwnedRecord extends TenantOwnedRecord
{
    protected static string $builder = InvalidStaticEloquentBuilder::class;

    protected ?string $table = 'tenant_owned_records';
}
