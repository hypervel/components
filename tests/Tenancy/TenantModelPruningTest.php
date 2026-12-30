<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantModelPruningTest;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\MassPrunable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Prunable;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

use function ucfirst;

class TenantModelPruningTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Create the tables used by the pruning models.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        Schema::create('prunable_tenant_records', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->boolean('expired')->default(false);
            $table->softDeletes();
        });

        Schema::create('prunable_global_records', static function (Blueprint $table): void {
            $table->id();
            $table->boolean('expired')->default(false);
        });
    }

    /**
     * @param class-string<Model> $model
     */
    #[DataProvider('tenantPrunableModels')]
    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testModelPruneFailsClosedWithoutTenantContext(string $model, bool $pretend): void
    {
        $parameters = ['--model' => [$model]];

        if ($pretend) {
            $parameters['--pretend'] = true;
        }

        $this->expectException(TenantContextMissingException::class);

        (void) $this->artisan('model:prune', $parameters);
    }

    /**
     * Provide TenantScoped Prunable and MassPrunable models across real and pretend pruning.
     *
     * @return iterable<string, array{class-string<Model>, bool}>
     */
    public static function tenantPrunableModels(): iterable
    {
        yield 'prunable' => [TenantPrunableRecord::class, false];
        yield 'prunable pretend' => [TenantPrunableRecord::class, true];
        yield 'mass prunable' => [TenantMassPrunableRecord::class, false];
        yield 'mass prunable pretend' => [TenantMassPrunableRecord::class, true];
    }

    public function testGlobalModelsPruneWithoutTenantContext(): void
    {
        $expiredA = GlobalPrunableRecord::create(['expired' => true]);
        $liveA = GlobalPrunableRecord::create(['expired' => false]);

        $this->artisan('model:prune', [
            '--model' => [GlobalPrunableRecord::class],
        ])->assertSuccessful();

        $this->assertNull(GlobalPrunableRecord::query()->find($expiredA->id));
        $this->assertNotNull(GlobalPrunableRecord::query()->find($liveA->id));

        $expiredB = GlobalMassPrunableRecord::create(['expired' => true]);
        $liveB = GlobalMassPrunableRecord::create(['expired' => false]);

        $this->artisan('model:prune', [
            '--model' => [GlobalMassPrunableRecord::class],
        ])->assertSuccessful();

        $this->assertNull(GlobalMassPrunableRecord::query()->find($expiredB->id));
        $this->assertNotNull(GlobalMassPrunableRecord::query()->find($liveB->id));
    }

    /**
     * @param class-string<Model> $model
     */
    #[DataProvider('tenantPrunableModelClasses')]
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testTenantsRunModelPruneDeletesOnlyTargetTenantRows(string $model): void
    {
        $tenantA = $this->createTenant('alpha');
        $tenantB = $this->createTenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenantARecords = $tenancy->forTenant($tenantA, static function () use ($model): array {
            $expired = $model::create(['expired' => true]);
            $softDeleted = $model::create(['expired' => true]);
            $softDeleted->delete();
            $live = $model::create(['expired' => false]);

            return [$expired->id, $softDeleted->id, $live->id];
        });

        $tenantBRecords = $tenancy->forTenant($tenantB, static function () use ($model): array {
            $expired = $model::create(['expired' => true]);
            $softDeleted = $model::create(['expired' => true]);
            $softDeleted->delete();

            return [$expired->id, $softDeleted->id];
        });

        $this->artisan('tenants:run', [
            '--tenant' => $tenantA->slug,
            'artisan_command' => ['model:prune', '--model=' . $model],
        ])->assertSuccessful();

        $tenancy->forTenant($tenantA, function () use ($model, $tenantARecords): void {
            $this->assertNull($model::withTrashed()->find($tenantARecords[0]));
            $this->assertNull($model::withTrashed()->find($tenantARecords[1]));
            $this->assertNotNull($model::withTrashed()->find($tenantARecords[2]));
        });

        $tenancy->forTenant($tenantB, function () use ($model, $tenantBRecords): void {
            $this->assertNotNull($model::withTrashed()->find($tenantBRecords[0]));
            $this->assertNotNull($model::withTrashed()->find($tenantBRecords[1]));
        });
    }

    /**
     * @param class-string<Model> $model
     */
    #[DataProvider('tenantPrunableModelClasses')]
    public function testArchivedTenantCannotPruneRows(string $model): void
    {
        $tenant = $this->createTenant('archived-tenant');
        $tenancy = $this->app->make(TenancyManager::class);

        $recordId = $tenancy->forTenant(
            $tenant,
            static fn (): int => $model::create(['expired' => true])->id,
        );

        DB::table($tenant->getTable())
            ->where($tenant->getKeyName(), $tenant->getTenantKey())
            ->update(['status' => TenantStatus::Archived->value]);
        $archived = $tenant->refresh();

        if ($model === TenantMassPrunableRecord::class) {
            try {
                $tenancy->forTenant($archived, function () use ($model): void {
                    $this->artisan('model:prune', ['--model' => [$model]])->assertSuccessful();
                });
                $this->fail('Archived tenant allowed mass model pruning.');
            } catch (TenantArchivedException) {
            }
        } else {
            // Prunable::pruneAll() catches per-model exceptions and reports them to ExceptionHandler.
            $reported = [];
            $handler = Double::for(ExceptionHandler::class)->strict();
            $handler->expects('report')
                ->times(1)
                ->resolves(static function (Throwable $exception) use (&$reported): void {
                    $reported[] = $exception;
                });
            $this->app->instance(ExceptionHandler::class, $handler);

            $tenancy->forTenant($archived, function () use ($model): void {
                $this->artisan('model:prune', ['--model' => [$model]])
                    ->assertOutputContains('No prunable')
                    ->assertSuccessful();
            });

            $this->assertCount(1, $reported);
            $this->assertInstanceOf(TenantArchivedException::class, $reported[0]);
        }

        $tenancy->forTenant($archived, function () use ($model, $recordId): void {
            $this->assertNotNull($model::withTrashed()->find($recordId));
        });
    }

    /**
     * Provide TenantScoped Prunable and MassPrunable model classes.
     *
     * @return iterable<string, array{class-string<Model>}>
     */
    public static function tenantPrunableModelClasses(): iterable
    {
        yield 'prunable' => [TenantPrunableRecord::class];
        yield 'mass prunable' => [TenantMassPrunableRecord::class];
    }

    /**
     * Create an active tenant.
     */
    protected function createTenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }
}

class TenantPrunableRecord extends Model
{
    use Prunable;
    use SoftDeletes;
    use TenantScoped;

    protected ?string $table = 'prunable_tenant_records';

    public bool $timestamps = false;

    protected array $fillable = ['expired'];

    public function prunable(): Builder
    {
        return static::query()->where('expired', true);
    }
}

class TenantMassPrunableRecord extends Model
{
    use MassPrunable;
    use SoftDeletes;
    use TenantScoped;

    protected ?string $table = 'prunable_tenant_records';

    public bool $timestamps = false;

    protected array $fillable = ['expired'];

    public function prunable(): Builder
    {
        return static::query()->where('expired', true);
    }
}

class GlobalPrunableRecord extends Model
{
    use Prunable;

    protected ?string $table = 'prunable_global_records';

    public bool $timestamps = false;

    protected array $fillable = ['expired'];

    public function prunable(): Builder
    {
        return static::query()->where('expired', true);
    }
}

class GlobalMassPrunableRecord extends Model
{
    use MassPrunable;

    protected ?string $table = 'prunable_global_records';

    public bool $timestamps = false;

    protected array $fillable = ['expired'];

    public function prunable(): Builder
    {
        return static::query()->where('expired', true);
    }
}
