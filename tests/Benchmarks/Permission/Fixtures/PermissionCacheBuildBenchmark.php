<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Permission\Fixtures;

use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Permission\TestCase;

use function array_chunk;
use function count;
use function fwrite;
use function gc_collect_cycles;
use function getenv;
use function hash;
use function hrtime;
use function intdiv;
use function json_encode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function min;
use function round;
use function serialize;
use function sort;

class PermissionCacheBuildBenchmark extends TestCase
{
    #[DefineEnvironment('usesTeams')]
    public function testItMeasuresCacheBuildTimeAndPeakMemory(): void
    {
        $this->setUpTeams();

        $roleCount = (int) (getenv('BENCH_ROLES') ?: 2000);
        $permissionCount = (int) (getenv('BENCH_PERMISSIONS') ?: 77);
        $linksPerRole = min((int) (getenv('BENCH_LINKS_PER_ROLE') ?: 33), $permissionCount);

        $permissionIds = [];
        for ($index = 0; $index < $permissionCount; ++$index) {
            $permissionIds[] = DB::table('permissions')->insertGetId(['name' => "bench-{$index}", 'guard_name' => 'web']);
        }

        $roles = [];
        for ($index = 0; $index < $roleCount; ++$index) {
            $roles[] = ['name' => 'bench-role-' . ($index % 30), 'guard_name' => 'web', 'team_test_id' => intdiv($index, 30) + 10];
        }
        foreach (array_chunk($roles, 500) as $chunk) {
            DB::table('roles')->insert($chunk);
        }
        $roleIds = DB::table('roles')->where('name', 'like', 'bench-role-%')->pluck('id')->all();

        $links = [];
        foreach ($roleIds as $position => $roleId) {
            for ($offset = 0; $offset < $linksPerRole; ++$offset) {
                $links[] = ['permission_test_id' => $permissionIds[($position + $offset) % $permissionCount], 'role_test_id' => $roleId];
            }
            if (count($links) >= 5000) {
                DB::table('role_has_permissions')->insert($links);
                $links = [];
            }
        }
        if ($links) {
            DB::table('role_has_permissions')->insert($links);
        }
        unset($roles, $chunk, $links);

        $registrar = getenv('BENCH_EAGER_LOADING')
            ? new class($this->app->make(ConfigRepository::class), $this->app, $this->app->make(ModelCacheCoordinator::class)) extends PermissionRegistrar {
                protected function getPermissionsWithRoles(?string $permissionClass = null): Collection
                {
                    $permissionClass ??= $this->permissionClass;

                    return $permissionClass::select()->with('roles')->get();
                }
            }
        : $this->app->make(PermissionRegistrar::class);
        $times = [];
        $buildPeak = 0;
        DB::enableQueryLog();
        for ($run = 0; $run < 3; ++$run) {
            $registrar->forgetCachedPermissions();
            $registrar->clearPermissionsCollection();
            DB::flushQueryLog();
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $start = hrtime(true);
            $registrar->hasDeniedRolePermissions();
            $times[] = (hrtime(true) - $start) / 1e6;
            $buildPeak = memory_get_peak_usage() - $before;
        }
        sort($times);
        $queryCount = count(DB::getQueryLog());
        $envelope = $registrar->getCacheRepository()->get($registrar->getCacheKey());
        $payload = $envelope['value'];

        fwrite(STDOUT, json_encode([
            'roles' => count($roleIds),
            'permissions' => $permissionCount,
            'role_permission_links' => DB::table('role_has_permissions')->count(),
            'build_ms' => round($times[1]),
            'build_peak_bytes' => $buildPeak,
            'queries' => $queryCount,
            'cache_sha256' => hash('sha256', serialize($payload)),
        ], JSON_PRETTY_PRINT) . PHP_EOL);

        $this->assertCount($permissionCount + 5, $payload['permissions']);
    }
}
