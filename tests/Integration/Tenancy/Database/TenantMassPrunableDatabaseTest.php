<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database\TenantMassPrunableDatabaseTest;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\MassPrunable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function in_array;
use function ltrim;
use function str_contains;
use function stripos;
use function ucfirst;

class TenantMassPrunableDatabaseTest extends TestCase
{
    use DatabaseMigrations;

    protected function afterRefreshingDatabase(): void
    {
        Schema::create('joined_prune_groups', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->boolean('expired')->default(false);
        });

        Schema::create('joined_prunable_items', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->unsignedBigInteger('group_id');
            $table->string('name');
            $table->softDeletes();
        });
    }

    /**
     * Remove dependent fixtures before migration rollback.
     */
    protected function tearDownInCoroutine(): void
    {
        // Rollback runs before callbacks registered in afterRefreshingDatabase.
        Schema::dropIfExists('joined_prunable_items');
        Schema::dropIfExists('joined_prune_groups');
    }

    #[Group('tenancy-security-invariant-write-ownership')]
    public function testJoinedSoftDeletableMassPrunableScopesCandidateBatchesToCurrentTenant(): void
    {
        $tenantA = $this->createTenant('alpha');
        $tenantB = $this->createTenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        // Insert Tenant B rows before Tenant A so B owns the lowest IDs under chunk size 1.
        $tenantBIds = $tenancy->forTenant($tenantB, static function (): array {
            $expiredGroup = JoinedPruneGroup::create(['expired' => true]);
            $active = JoinedPrunableItem::create(['group_id' => $expiredGroup->id, 'name' => 'b-active']);
            $trashed = JoinedPrunableItem::create(['group_id' => $expiredGroup->id, 'name' => 'b-trashed']);
            $trashed->delete();

            return [$active->id, $trashed->id];
        });

        $tenantAIds = $tenancy->forTenant($tenantA, static function (): array {
            $expiredGroup = JoinedPruneGroup::create(['expired' => true]);
            $liveGroup = JoinedPruneGroup::create(['expired' => false]);
            $active = JoinedPrunableItem::create(['group_id' => $expiredGroup->id, 'name' => 'a-active']);
            $trashed = JoinedPrunableItem::create(['group_id' => $expiredGroup->id, 'name' => 'a-trashed']);
            $trashed->delete();
            $kept = JoinedPrunableItem::create(['group_id' => $liveGroup->id, 'name' => 'a-kept']);

            return [$active->id, $trashed->id, $kept->id];
        });

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'joined_prunable_items')) {
                $queries[] = $query;
            }
        });

        $pruned = $tenancy->forTenant(
            $tenantA,
            static fn (): int => (new JoinedPrunableItem)->pruneAll(chunkSize: 1),
        );

        $this->assertSame(2, $pruned);
        $this->assertNotEmpty($queries);

        $selectQueries = 0;
        foreach ($queries as $query) {
            if (stripos(ltrim($query->sql), 'select') === 0) {
                ++$selectQueries;
                $this->assertStringContainsString('tenant_id', $query->sql);
                $this->assertContains($tenantA->getTenantKey(), $query->bindings);
                $this->assertNotContains($tenantB->getTenantKey(), $query->bindings);
            }
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertGreaterThanOrEqual(2, $selectQueries);
        }

        $tenancy->forTenant($tenantA, function () use ($tenantAIds): void {
            $this->assertNull(JoinedPrunableItem::withTrashed()->find($tenantAIds[0]));
            $this->assertNull(JoinedPrunableItem::withTrashed()->find($tenantAIds[1]));
            $this->assertNotNull(JoinedPrunableItem::withTrashed()->find($tenantAIds[2]));
        });

        $tenancy->forTenant($tenantB, function () use ($tenantBIds): void {
            $this->assertNotNull(JoinedPrunableItem::withTrashed()->find($tenantBIds[0]));
            $this->assertNotNull(JoinedPrunableItem::withTrashed()->find($tenantBIds[1]));
        });
    }

    #[Group('tenancy-security-invariant-scope-context-required')]
    public function testJoinedSoftDeletableMassPrunableFailsClosedWithoutTenantBeforeQuerying(): void
    {
        $executed = [];
        DB::listen(static function (QueryExecuted $query) use (&$executed): void {
            if (str_contains($query->sql, 'joined_prunable_items')) {
                $executed[] = $query->sql;
            }
        });

        try {
            (new JoinedPrunableItem)->pruneAll(chunkSize: 1);
            $this->fail('Joined mass pruning succeeded without tenant context.');
        } catch (TenantContextMissingException) {
            $this->assertSame([], $executed);
        }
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

class JoinedPruneGroup extends Model
{
    use TenantScoped;

    protected ?string $table = 'joined_prune_groups';

    public bool $timestamps = false;

    protected array $fillable = ['expired'];
}

class JoinedPrunableItem extends Model
{
    use MassPrunable;
    use SoftDeletes;
    use TenantScoped;

    protected ?string $table = 'joined_prunable_items';

    public bool $timestamps = false;

    protected array $fillable = ['group_id', 'name'];

    public function prunable(): Builder
    {
        return static::query()
            ->join('joined_prune_groups', function ($join): void {
                $join->on('joined_prune_groups.id', '=', 'joined_prunable_items.group_id')
                    ->on('joined_prune_groups.tenant_id', '=', 'joined_prunable_items.tenant_id');
            })
            ->where('joined_prune_groups.expired', true)
            ->orderBy('joined_prunable_items.id');
    }
}
