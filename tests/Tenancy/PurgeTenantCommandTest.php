<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Console\Kernel;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Tenancy\Actions\PurgeTenant;
use Hypervel\Tenancy\Console\PurgeTenantCommand;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlan;
use Hypervel\Tenancy\Database\Purge\TenantPurgePlanTable;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class PurgeTenantCommandTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    /**
     * Assert plan-only mode renders every review fact without mutation.
     */
    public function testRendersPlanOnlyForAnIneligibleLandlord(): void
    {
        $landlord = Tenant::query()->findOrFail(Tenant::LANDLORD_KEY);
        $plan = new TenantPurgePlan([
            new TenantPurgePlanTable(
                table: 'projects',
                strategy: PurgeStrategy::Raw,
                deferredColumns: ['parent_id'],
                estimatedRows: 12,
            ),
        ]);
        $purge = Double::for(PurgeTenant::class)->strict();
        $purge->expects('plan')
            ->with(Argument::satisfies(fn (Tenant $tenant): bool => $tenant->is($landlord)))
            ->returns($plan);
        $purge->expects('handle')->never();
        $this->app->instance(PurgeTenant::class, $purge);

        $this->artisan('tenants:purge', [
            'tenant' => Tenant::LANDLORD_SLUG,
            '--plan' => true,
        ])
            ->expectsTable(
                [
                    'Tenant Key',
                    'Status',
                    'Purge Deadline',
                    'Ordinary Purge Eligible (Snapshot)',
                ],
                [[
                    Tenant::LANDLORD_KEY,
                    TenantStatus::Active->value,
                    'none',
                    'no',
                ]],
            )
            ->expectsTable(
                [
                    'Table',
                    'Strategy',
                    'Purge Model',
                    'Deferred Columns',
                    'Estimated Rows',
                ],
                [[
                    'projects',
                    PurgeStrategy::Raw->value,
                    'none',
                    'parent_id',
                    12,
                ]],
            )
            ->assertSuccessful();
    }

    /**
     * Assert an ineligible snapshot refuses mutation before confirmation.
     */
    public function testRejectsAnIneligibleTenantBeforeConfirmation(): void
    {
        $tenant = Tenant::factory()->create([
            'status' => TenantStatus::Active,
        ]);
        $plan = new TenantPurgePlan([]);
        $purge = Double::for(PurgeTenant::class)->strict();
        $purge->expects('plan')
            ->returns($plan);
        $purge->expects('handle')->never();
        $this->app->instance(PurgeTenant::class, $purge);

        $this->artisan('tenants:purge', [
            'tenant' => $tenant->slug,
        ])
            ->expectsOutputToContain(
                "Tenant [{$tenant->id}] is not currently eligible for ordinary purge.",
            )
            ->assertFailed();
    }

    /**
     * Assert non-interactive execution refuses the destructive confirmation.
     */
    public function testNonInteractiveExecutionRefusesPurge(): void
    {
        $tenant = Tenant::factory()->create([
            'status' => TenantStatus::Provisioning,
        ]);
        $plan = new TenantPurgePlan([]);
        $purge = Double::for(PurgeTenant::class)->strict();
        $purge->expects('plan')
            ->returns($plan);
        $purge->expects('handle')->never();
        $this->app->instance(PurgeTenant::class, $purge);

        $input = new ArrayInput(['tenant' => $tenant->slug]);
        $input->setInteractive(false);
        $output = new BufferedOutput;

        $this->assertSame(
            PurgeTenantCommand::FAILURE,
            $this->app->make(Kernel::class)
                ->getArtisan()
                ->find('tenants:purge')
                ->run(
                    $input,
                    $output,
                ),
        );
        $this->assertStringContainsString(
            'The tenant was not purged.',
            $output->fetch(),
        );
    }

    /**
     * Assert confirmation starts the exact reviewed plan.
     */
    public function testConfirmationPassesTheRenderedPlanToTheAction(): void
    {
        $tenant = Tenant::factory()->create([
            'status' => TenantStatus::Provisioning,
        ]);
        $plan = new TenantPurgePlan([]);
        $operationUuid = '0198592b-8600-7d65-9526-fcc2d278bd79';
        $purge = Double::for(PurgeTenant::class)->strict();
        $purge->expects('plan')
            ->returns($plan);
        $purge->expects('handle')
            ->with(
                Argument::satisfies(fn (Tenant $target): bool => $target->is($tenant)),
                Argument::same($plan),
            )
            ->returns($operationUuid);
        $this->app->instance(PurgeTenant::class, $purge);

        $this->artisan('tenants:purge', [
            'tenant' => $tenant->slug,
        ])
            ->expectsConfirmation(
                "Permanently purge tenant [{$tenant->id}] and all of its owned data?",
                'yes',
            )
            ->expectsOutputToContain(
                "Started tenant purge operation [{$operationUuid}].",
            )
            ->assertSuccessful();
    }
}
