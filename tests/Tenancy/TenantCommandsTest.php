<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\AfterHandle;
use Hypervel\Console\Events\BeforeHandle;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Actions\CloseRecoveryWindow;
use Hypervel\Tenancy\Actions\ExportTenant;
use Hypervel\Tenancy\Actions\ImportTenant;
use Hypervel\Tenancy\Actions\RestoreTenant;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

use function array_keys;

class TenantCommandsTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    /**
     * Assert create and list commands expose customer tenants.
     */
    public function testCreatesAndListsCustomerTenants(): void
    {
        $this->artisan('tenants:create', [
            'name' => 'Acme',
            'slug' => 'acme',
        ])->assertSuccessful();
        $this->artisan('tenants:create', [
            'name' => 'Beta',
            'slug' => 'beta',
            '--status' => TenantStatus::Provisioning->value,
        ])->assertSuccessful();

        $active = Tenant::query()->where('slug', 'acme')->sole();
        $provisioning = Tenant::query()->where('slug', 'beta')->sole();

        $this->assertSame(TenantStatus::Active, $active->status);
        $this->assertSame(
            TenantStatus::Provisioning,
            $provisioning->status,
        );

        $this->artisan('tenants:list', [
            '--status' => TenantStatus::Active->value,
        ])
            ->expectsTable(
                ['Key', 'Slug', 'Status', 'Created At'],
                [[
                    $active->id,
                    'acme',
                    TenantStatus::Active->value,
                    (string) $active->created_at,
                ]],
            )
            ->assertSuccessful();
    }

    public function testSuspendUsesTheCurrentOwnerOfAReassignedSlug(): void
    {
        $previous = Tenant::factory()->create(['slug' => 'acme']);
        $current = Tenant::factory()->create(['slug' => 'beta']);
        $this->app->make(TenantRepository::class)->findBySlug('acme');

        // Leave the worker's local copy untouched, as a rename on another server would.
        DB::table('tenants')->where('id', $previous->id)->update(['slug' => 'renamed']);
        DB::table('tenants')->where('id', $current->id)->update(['slug' => 'acme']);

        $this->artisan('tenants:suspend', ['tenant' => 'acme'])->assertSuccessful();

        $this->assertSame(TenantStatus::Suspended, $current->fresh()->status);
        $this->assertSame(TenantStatus::Active, $previous->fresh()->status);
    }

    /**
     * Assert lifecycle commands invoke their owning transitions.
     */
    public function testRunsOrdinaryLifecycleTransitions(): void
    {
        $tenant = Tenant::factory()->create([
            'status' => TenantStatus::Active,
        ]);

        $this->artisan('tenants:suspend', [
            'tenant' => $tenant->slug,
        ])->assertSuccessful();
        $this->assertSame(
            TenantStatus::Suspended,
            $tenant->fresh()->status,
        );

        $this->artisan('tenants:activate', [
            'tenant' => $tenant->slug,
        ])->assertSuccessful();
        $this->assertSame(
            TenantStatus::Active,
            $tenant->fresh()->status,
        );

        $this->artisan('tenants:maintenance', [
            'tenant' => $tenant->slug,
        ])->assertSuccessful();
        $this->assertSame(
            TenantStatus::Maintenance,
            $tenant->fresh()->status,
        );

        $this->artisan('tenants:maintenance', [
            'tenant' => $tenant->slug,
            '--disable' => true,
        ])->assertSuccessful();
        $this->assertSame(
            TenantStatus::Active,
            $tenant->fresh()->status,
        );
    }

    /**
     * Assert lock-owning lifecycle commands remain thin action shells.
     */
    public function testDelegatesLockOwningLifecycleCommands(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = Tenant::factory()->create();
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now()->addHour();
            $tenant->save();
        });
        $archive = Double::for(ArchiveTenant::class)->strict();
        $archive->expects('handle')
            ->with(Argument::satisfies(fn (Tenant $target): bool => $target->is($tenant)))
            ->returns($tenant);
        $restore = Double::for(RestoreTenant::class)->strict();
        $restore->expects('handle')
            ->with(Argument::satisfies(fn (Tenant $target): bool => $target->is($tenant)))
            ->returns($tenant);
        $close = Double::for(CloseRecoveryWindow::class)->strict();
        $close->expects('handle')
            ->with(Argument::satisfies(fn (Tenant $target): bool => $target->is($tenant)))
            ->returns($tenant);
        $this->app->instance(ArchiveTenant::class, $archive);
        $this->app->instance(RestoreTenant::class, $restore);
        $this->app->instance(CloseRecoveryWindow::class, $close);

        $this->artisan('tenants:archive', [
            'tenant' => $tenant->slug,
        ])->assertSuccessful();
        $this->artisan('tenants:restore', [
            'tenant' => $tenant->slug,
        ])->assertSuccessful();
        $this->artisan('tenants:purge:authorize-early', [
            'tenant' => $tenant->slug,
        ])
            ->expectsOutputToContain(
                'Recovery deadline: ' . $tenant->purge_eligible_at,
            )
            ->expectsConfirmation(
                "Close the recovery window for tenant [{$tenant->id}]?",
                'yes',
            )
            ->assertSuccessful();
    }

    /**
     * Assert early purge authorization refuses a closed snapshot before prompting.
     */
    public function testEarlyPurgeAuthorizationRefusesAClosedWindow(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = Tenant::factory()->create();
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now()->subDay();
            $tenant->purge_eligible_at = CarbonImmutable::now();
            $tenant->save();
        });
        $close = Double::for(CloseRecoveryWindow::class)->strict();
        $close->expects('handle')->never();
        $this->app->instance(CloseRecoveryWindow::class, $close);

        $this->artisan('tenants:purge:authorize-early', [
            'tenant' => $tenant->slug,
        ])
            ->expectsOutputToContain('Recovery deadline')
            ->expectsOutputToContain(
                "Tenant [{$tenant->id}] does not have an open recovery window.",
            )
            ->assertFailed();
    }

    /**
     * Assert export and import commands start their owning pipelines.
     */
    public function testStartsTenantExportAndImportPipelines(): void
    {
        $tenant = Tenant::factory()->create();
        $export = Double::for(ExportTenant::class)->strict();
        $export->expects('handle')
            ->with(Argument::satisfies(fn (Tenant $target): bool => $target->is($tenant)), 'exports/acme')
            ->returns('export-operation');
        $import = Double::for(ImportTenant::class)->strict();
        $import->expects('handle')
            ->with('exports/acme')
            ->returns('import-operation');
        $this->app->instance(ExportTenant::class, $export);
        $this->app->instance(ImportTenant::class, $import);

        $this->artisan('tenants:export', [
            'tenant' => $tenant->slug,
            'path' => 'exports/acme',
        ])
            ->expectsOutputToContain(
                'Started tenant export operation [export-operation].',
            )
            ->assertSuccessful();
        $this->artisan('tenants:import', [
            'path' => 'exports/acme',
        ])
            ->expectsOutputToContain(
                'Started tenant import operation [import-operation].',
            )
            ->assertSuccessful();
    }

    /**
     * Assert lifecycle commands fail cleanly for an unknown tenant.
     */
    public function testRejectsAnUnknownTenant(): void
    {
        $events = [
            BeforeHandle::class => 0,
            AfterHandle::class => 0,
            AfterExecute::class => 0,
        ];

        foreach (array_keys($events) as $event) {
            $this->app->make(Dispatcher::class)->listen(
                $event,
                static function () use (&$events, $event): void {
                    ++$events[$event];
                },
            );
        }

        $this->artisan('tenants:suspend', [
            'tenant' => 'missing',
        ])
            ->expectsOutputToContain('Tenant [missing] was not found.')
            ->assertFailed();

        $this->assertSame(1, $events[BeforeHandle::class]);
        $this->assertSame(0, $events[AfterHandle::class]);
        $this->assertSame(1, $events[AfterExecute::class]);
    }
}
