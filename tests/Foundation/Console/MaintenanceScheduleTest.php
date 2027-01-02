<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Horizon\HorizonServiceProvider;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

use function array_keys;
use function explode;
use function ksort;

class MaintenanceScheduleTest extends TestCase
{
    /**
     * Register the optional packages that schedule maintenance.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [HorizonServiceProvider::class, PassportServiceProvider::class, SanctumServiceProvider::class, TelescopeServiceProvider::class];
    }

    #[WithConfig('telescope.enabled', true)]
    public function testPackagesScheduleBackgroundCommandsForTheSelectedStores(): void
    {
        config([
            'cache.default' => 'nested',
            'cache.stores.nested' => ['driver' => 'stack', 'stores' => ['database', 'stack']],
            'cache.stores.stack.stores' => ['redis' => ['ttl' => 3], 'database', 'other'],
            'cache.stores.redis.tags' => true,
            'cache.stores.other' => ['driver' => 'redis', 'tags' => true],
            'cache.stores.plain' => ['driver' => 'redis', 'tags' => false],
            'cache.stores.catalog' => ['driver' => 'redis', 'tags' => true],
            'rate-limiter.default' => 'database',
            'session.driver' => 'database',
            'telescope.pruning.keep_exceptions' => true,
            'sanctum.pruning.hours' => 48,
            'passport.key_store' => 'database',
        ]);

        $events = $this->commands();

        foreach ([
            'cache:prune-db-expired' => '11 * * * *',
            'cache:prune-stale-tags' => '43 3 * * *',
            'rate-limiter:prune' => '41 * * * *',
            'session:garbage-collect' => '27 * * * *',
            'auth:clear-resets' => '4,19,34,49 * * * *',
            'queue:prune-batches' => '23 2 * * *',
            'passport:keys:rotate' => '7 3 * * *',
            'passport:purge' => '53 2 * * *',
            'telescope:prune' => '13 1 * * *',
            'sanctum:prune-expired' => '37 1 * * *',
        ] as $command => $expression) {
            $this->assertSame($expression, $events[$command]->expression, $command);
            $this->assertTrue($events[$command]->runInBackground, $command);
            $this->assertTrue($events[$command]->onOneServer, $command);
            $this->assertTrue($events[$command]->withoutOverlapping, $command);
        }

        $this->assertSame("cache:prune-stale-tags 'redis' 'other' 'catalog'", $events['cache:prune-stale-tags']->command);
        $this->assertSame("cache:prune-db-expired 'database'", $events['cache:prune-db-expired']->command);
        $this->assertStringContainsString('--keep-exceptions', $events['telescope:prune']->command);
        $this->assertStringContainsString('--hours=48', $events['sanctum:prune-expired']->command);
        $this->assertSame('*/5 * * * *', $events['horizon:snapshot']->expression);
        $this->assertTrue($events['horizon:snapshot']->runInBackground);
        $this->assertArrayNotHasKey('queue:prune-failed', $events);
    }

    #[TestWith(['database', ['database', ' ']])]
    #[TestWith(['stale_tags', ['0', 0]])]
    public function testInvalidPruningTargetsFailBeforeDeduplication(string $task, array $stores): void
    {
        $key = "cache.pruning.{$task}.stores";
        config([$key => $stores]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);
        $this->commands();
    }

    public function testDatabaseCoordinationIsPrunedWithARedisDataCache(): void
    {
        config(['cache.default' => 'redis', 'cache.coordination_store' => 'database-coordination']);

        $this->assertSame("cache:prune-db-expired 'database-coordination'", $this->commands()['cache:prune-db-expired']->command);
    }

    public function testSchedulesRespectOverridesAndOmitInactiveStores(): void
    {
        config([
            'cache.default' => 'array',
            'cache.pruning.stale_tags.stores' => ['uploads', 'uploads'],
            'cache.pruning.stale_tags.schedule' => '9 2 * * *',
            'rate-limiter.default' => 'redis',
            'session.driver' => 'native',
            'auth.passwords.users.pruning.enabled' => false,
            'queue.batching.pruning.enabled' => false,
            'queue.failed.driver' => 'file',
            'queue.failed.pruning.enabled' => true,
            'passport.pruning.enabled' => false,
            'telescope.pruning.enabled' => false,
            'sanctum.pruning.enabled' => false,
            'horizon.metrics.snapshots.enabled' => false,
        ]);

        $events = $this->commands();
        $this->assertSame(['cache:prune-stale-tags', 'queue:prune-failed', 'session:garbage-collect'], array_keys($events));
        $this->assertSame("cache:prune-stale-tags 'uploads'", $events['cache:prune-stale-tags']->command);
        $this->assertSame('9 2 * * *', $events['cache:prune-stale-tags']->expression);
        $this->assertTrue($events['queue:prune-failed']->runInBackground);
        $this->assertFalse($events['queue:prune-failed']->onOneServer);
        $this->assertFalse($events['queue:prune-failed']->withoutOverlapping);
        $this->assertTrue($events['session:garbage-collect']->runInBackground);
        $this->assertFalse($events['session:garbage-collect']->onOneServer);
    }

    /**
     * Return scheduled commands indexed by name.
     *
     * @return array<string, Event>
     */
    protected function commands(): array
    {
        $commands = [];

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $commands[explode(' ', $event->command)[0]] = $event;
        }

        ksort($commands);

        return $commands;
    }
}
