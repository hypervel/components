<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ActivityLog\Database\Postgres;

use Hypervel\ActivityLog\ActivityLogServiceProvider;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithPostgresRls;
use Hypervel\Tests\Tenancy\TestCase;

use function array_filter;
use function array_unique;
use function array_values;
use function dirname;
use function str_starts_with;
use function strtolower;
use function trim;

#[RequiresDatabase('pgsql')]
class ActivityLogTenancyRlsTest extends TestCase
{
    use InteractsWithPostgresRls;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ActivityLogServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
        ]);
    }

    public function testBufferedMultiOwnerFlushUsesPerOwnerRlsSessionsInOneTransactionAndEnforcesPurgeFence(): void
    {
        $this->withIsolatedPostgresRls(
            'activity_log',
            ['activity_log'],
            static function (): void {
                /** @var Migration $migration */
                $migration = require dirname(__DIR__, 5)
                    . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';
                $migration->up();

                Schema::create('activity_rls_audit', static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->string('session_tenant');
                    $table->string('session_bypass');
                    $table->string('row_tenant');
                    $table->string('description');
                    $table->string('transaction_id');
                });

                $tenantVariable = config()->string('tenancy.rls.tenant_variable');
                $bypassVariable = config()->string('tenancy.rls.bypass_variable');

                // Record the live PostgreSQL RLS session variables and transaction ID on every insert.
                DB::unprepared(<<<SQL
                    create or replace function record_activity_rls_audit() returns trigger as $$
                    begin
                        insert into activity_rls_audit (session_tenant, session_bypass, row_tenant, description, transaction_id)
                        values (
                            coalesce(current_setting('{$tenantVariable}', true), ''),
                            coalesce(current_setting('{$bypassVariable}', true), ''),
                            NEW.tenant_id::text,
                            NEW.description,
                            txid_current()::text
                        );
                        return NEW;
                    end;
                    $$ language plpgsql;

                    create trigger activity_rls_audit_trigger
                    before insert on activity_log
                    for each row execute function record_activity_rls_audit();
                SQL);
            },
            function (TenancyManager $tenancy, string $tenantVariable, string $bypassVariable): void {
                config()->set([
                    'activity-log.buffer.enabled' => true,
                    'activity-log.buffer.batch_size' => 10,
                ]);

                $tenantA = Tenant::factory()->create(['slug' => 'act-rls-alpha']);
                $tenantB = Tenant::factory()->create(['slug' => 'act-rls-beta']);
                $buffer = $this->app->make(ActivityBuffer::class);

                $tenancy->setTenant($tenantA);
                activity()->log('a-1');
                activity()->log('a-2');
                $tenancy->setTenant($tenantB);
                activity()->log('b-1');
                $tenancy->setTenant($tenantA);
                activity()->log('a-3');
                $tenancy->forgetTenant();
                $tenancy->forLandlord(static fn () => activity()->log('landlord-1'));

                // Rolled-back staged activity must not appear in the subsequent flush.
                $tenancy->setTenant($tenantA);
                DB::beginTransaction();
                activity()->log('rolled-back-rls');
                DB::rollBack();

                // Flush while caller is positioned in tenant B to prove caller session state is restored.
                $tenancy->setTenant($tenantB);

                DB::flushQueryLog();
                DB::enableQueryLog();

                try {
                    $buffer->flush();
                    $queries = DB::getQueryLog();
                } finally {
                    DB::disableQueryLog();
                }

                // Caller tenant and RLS session return to tenant B with bypass disabled.
                $this->assertSame($tenantB->id, $tenancy->tenant()?->getTenantKey());
                $this->assertSame($tenantB->id, DB::scalar("select current_setting('{$tenantVariable}', true)"));
                $this->assertSame('false', DB::scalar("select current_setting('{$bypassVariable}', true)"));

                // Consecutive same-owner rows [a-1, a-2] stay batched -> 4 INSERT statements total.
                $insertQueries = array_values(array_filter(
                    $queries,
                    static fn (array $entry): bool => str_starts_with(strtolower(trim($entry['query'])), 'insert into'),
                ));
                $this->assertCount(4, $insertQueries);

                $auditRows = DB::table('activity_rls_audit')->orderBy('id')->get();
                $this->assertCount(5, $auditRows);
                $this->assertCount(1, array_unique($auditRows->pluck('transaction_id')->all()));

                foreach ($auditRows as $row) {
                    $this->assertSame($row->row_tenant, $row->session_tenant);
                    $this->assertSame('false', $row->session_bypass);
                }

                // RLS enforces strict read isolation for each owner and rejects unscoped queries.
                $tenancy->forgetTenant();
                $this->assertRlsRejectsUnscopedQuery(static fn (): int => DB::table('activity_log')->count());

                $tenancy->forTenant($tenantA, function (): void {
                    $this->assertSame(['a-1', 'a-2', 'a-3'], Activity::query()->orderBy('id')->pluck('description')->all());
                });
                $tenancy->forTenant($tenantB, function (): void {
                    $this->assertSame(['b-1'], Activity::query()->pluck('description')->all());
                });
                $tenancy->forLandlord(function (): void {
                    $this->assertSame(['landlord-1'], Activity::query()->pluck('description')->all());
                });

                // Deferred batch fails atomically when an owner is purge-fenced before flush.
                $tenancy->setTenant($tenantA);
                activity()->log('fenced-a');
                $tenancy->setTenant($tenantB);
                activity()->log('fenced-b');
                $tenancy->forgetTenant();

                DB::table('tenants')->where('id', $tenantA->id)->update([
                    'purge_started_at' => CarbonImmutable::now(),
                ]);

                $this->assertThrows(
                    static fn () => $buffer->flush(),
                    TenantArchivedException::class,
                );

                $tenancy->forTenant($tenantB, function (): void {
                    $this->assertSame(['b-1'], Activity::query()->pluck('description')->all());
                });
            },
            globalTables: ['activity_rls_audit'],
        );
    }

    public function testActivityLogCleanRespectsPostgresRlsForSelectedTenantAndCentralMaintenance(): void
    {
        $this->withIsolatedPostgresRls(
            'activity_log_clean',
            ['activity_log'],
            static function (): void {
                /** @var Migration $migration */
                $migration = require dirname(__DIR__, 5)
                    . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';
                $migration->up();
            },
            function (TenancyManager $tenancy, string $tenantVariable, string $bypassVariable): void {
                $tenantA = Tenant::factory()->create(['slug' => 'clean-rls-alpha']);
                $tenantB = Tenant::factory()->create(['slug' => 'clean-rls-beta']);
                $archived = Tenant::factory()->create(['slug' => 'clean-rls-archived']);

                $old = CarbonImmutable::now()->subDays(10)->format('Y-m-d H:i:s');
                $fresh = CarbonImmutable::now()->format('Y-m-d H:i:s');

                $insertFor = static function (Tenant $owner, string $description, string $createdAt) use ($tenancy): void {
                    $tenancy->forTenant($owner, static function () use ($owner, $description, $createdAt): void {
                        DB::table('activity_log')->insert([
                            'id' => (string) Str::uuid7(),
                            'tenant_id' => $owner->id,
                            'log_name' => 'default',
                            'description' => $description,
                            'created_at' => $createdAt,
                            'updated_at' => $createdAt,
                        ]);
                    });
                };

                $insertFor($tenantA, 'a-old', $old);
                $insertFor($tenantA, 'a-fresh', $fresh);
                $insertFor($tenantB, 'b-old', $old);
                $insertFor($archived, 'archived-old', $old);

                $tenancy->forLandlord(static function () use ($old): void {
                    DB::table('activity_log')->insert([
                        'id' => (string) Str::uuid7(),
                        'tenant_id' => Tenant::LANDLORD_KEY,
                        'log_name' => 'default',
                        'description' => 'landlord-old',
                        'created_at' => $old,
                        'updated_at' => $old,
                    ]);
                });

                DB::table('tenants')->where('id', $archived->id)->update([
                    'status' => TenantStatus::Archived->value,
                    'archived_at' => CarbonImmutable::now(),
                    'purge_eligible_at' => CarbonImmutable::now()->addDay(),
                ]);

                // Selected tenant A cleans only A under ordinary non-bypassed RLS.
                $tenancy->forTenant($tenantA, function () use ($tenantA, $tenantVariable, $bypassVariable): void {
                    $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])
                        ->expectsOutputToContain('Deleted 1 record(s)')
                        ->assertSuccessful();

                    $this->assertSame($tenantA->id, DB::scalar("select current_setting('{$tenantVariable}', true)"));
                    $this->assertSame('false', DB::scalar("select current_setting('{$bypassVariable}', true)"));
                });

                // Central maintenance cleans B + landlord while preserving archived C and A's fresh row.
                $this->artisan('activity-log:clean', ['--days' => 7, '--force' => true])
                    ->expectsOutputToContain('Deleted 2 record(s)')
                    ->assertSuccessful();

                $this->assertSame('', DB::scalar("select current_setting('{$tenantVariable}', true)"));
                $this->assertSame('false', DB::scalar("select current_setting('{$bypassVariable}', true)"));

                $remaining = $tenancy->withoutTenantScope(
                    static fn (): array => DB::table('activity_log')->orderBy('description')->pluck('description')->all(),
                );
                $this->assertSame(['a-fresh', 'archived-old'], $remaining);
            },
        );
    }
}
